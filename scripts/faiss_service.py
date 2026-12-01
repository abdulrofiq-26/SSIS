"""Flask service for dual-model CBIR backed by persistent FAISS indexes.

Run from the project root with the Python environment containing TensorFlow,
FAISS, Flask, NumPy, and Pillow installed:
    python scripts/faiss_service.py
Endpoints use multipart/form-data for image uploads:
    POST /index  image=<file>, image_id=<integer>, model=resnet|mobilenet
    POST /search image=<file>, model=resnet|mobilenet, top_k=<integer>
    POST /delete image_id=<integer>, model=resnet|mobilenet
    GET  /health
"""

from __future__ import annotations
import os
import threading
import time
from pathlib import Path
from typing import Dict
import faiss
import numpy as np
from flask import Flask, jsonify, request
from PIL import Image, UnidentifiedImageError

# --- Import model yang kompatibel dengan TensorFlow 2.x lama DAN Keras 3 ---
# Keras 3 (bawaan TF >= 2.16) menghapus `MobileNetV3Small` dari submodule
# `tensorflow.keras.applications.mobilenet_v3`; kelas itu kini hanya ada di
# `keras.applications` / `tensorflow.keras.applications`. Karena itu kita coba
# beberapa jalur import secara berurutan agar service tetap jalan di kedua versi.
try:
    from keras.applications import MobileNetV3Small
    from keras.applications.mobilenet_v3 import preprocess_input as mobilenet_preprocess_input
    from keras.applications.resnet50 import ResNet50, preprocess_input as resnet_preprocess_input
    from keras.utils import img_to_array as keras_img_to_array
except ImportError:  # TF < 2.16 (Keras 2.x)
    from tensorflow.keras.applications import MobileNetV3Small
    from tensorflow.keras.applications.mobilenet_v3 import preprocess_input as mobilenet_preprocess_input
    from tensorflow.keras.applications.resnet50 import ResNet50, preprocess_input as resnet_preprocess_input
    from tensorflow.keras.preprocessing.image import img_to_array as keras_img_to_array
app = Flask(__name__)
app.config["MAX_CONTENT_LENGTH"] = 16 * 1024 * 1024  # 16 MiB upload limit
PROJECT_ROOT = Path(__file__).resolve().parent.parent
FAISS_DIR = PROJECT_ROOT / "storage" / "app" / "faiss_db"
FAISS_DIR.mkdir(parents=True, exist_ok=True)

# ResNet50 produces 2048 pooled features; MobileNetV3Small produces 576.
# Model-derived dimensions are checked against each persisted index at startup.
print("[faiss_service] ResNet50...", flush=True)
RESNET_MODEL = ResNet50(weights="imagenet", include_top=False, pooling="avg")
print("[faiss_service] Loading MobileNetV3Small...", flush=True)
MOBILENET_MODEL = MobileNetV3Small(weights="imagenet", include_top=False, pooling="avg")
print("[faiss_service] Both models are ready.", flush=True)

MODELS = {
    "resnet": (RESNET_MODEL, resnet_preprocess_input, FAISS_DIR / "resnet.index"),
    "mobilenet": (
        MOBILENET_MODEL,
        mobilenet_preprocess_input,
        FAISS_DIR / "mobilenet.index",
    ),
}

# Serialize FAISS read/write and mutation per model. Model inference also gets its
# own lock so concurrent Flask requests do not race through the same Keras model.
INDEX_LOCKS: Dict[str, threading.RLock] = {
    name: threading.RLock() for name in MODELS
}
MODEL_LOCKS: Dict[str, threading.RLock] = {
    name: threading.RLock() for name in MODELS
}


def _load_or_create_index(name: str, model) -> faiss.IndexIDMap:
    dimension = int(model.output_shape[-1])
    index_path = MODELS[name][2]

    if index_path.is_file():
        index = faiss.read_index(str(index_path))
        if not isinstance(index, faiss.IndexIDMap):
            raise RuntimeError(
                f"Index {index_path} bukan IndexIDMap; pindahkan/hapus index "
                "lama sebelum membuat index FAISS baru."
            )
        if int(index.d) != dimension:
            raise RuntimeError(
                f"Dimensi index {index_path} adalah {index.d}, "
                f"sedangkan model {name} menghasilkan {dimension}. "
                "Index perlu dibangun ulang."
            )
        print(
            f"[faiss_service] Loaded {name} index ({index.ntotal} vectors).",
            flush=True,
        )
        return index
    index = faiss.IndexIDMap(faiss.IndexFlatL2(dimension))
    print(
        f"[faiss_service] Created empty {name} index (dimension={dimension}).",
        flush=True,
    )
    return index
INDEXES: Dict[str, faiss.IndexIDMap] = {
    name: _load_or_create_index(name, model_and_preprocess[0])
    for name, model_and_preprocess in MODELS.items()
}


def _save_index(name: str) -> None:
    """Persist an index atomically, so a partial write won't replace a valid file."""
    index_path = MODELS[name][2]
    temporary_path = index_path.with_suffix(index_path.suffix + ".tmp")
    try:
        faiss.write_index(INDEXES[name], str(temporary_path))
        os.replace(temporary_path, index_path)
    finally:
        if temporary_path.exists():
            temporary_path.unlink()


def _parse_model(value: str | None) -> str:
    model_name = (value or "").strip().lower()
    if model_name not in MODELS:
        raise ValueError("Parameter 'model' harus bernilai 'resnet' atau 'mobilenet'.")
    return model_name

def _parse_positive_int(value: str | None, parameter: str) -> int:
    try:
        parsed = int(value)  # type: ignore[arg-type]
    except (TypeError, ValueError):
        raise ValueError(f"Parameter '{parameter}' harus berupa bilangan bulat.")
    if parsed <= 0:
        raise ValueError(f"Parameter '{parameter}' harus lebih besar dari 0.")
    return parsed

def _extract_features(image_file, model_name: str) -> np.ndarray:
    """Decode, RGB-convert, resize, preprocess, and extract a flat float32 vector."""
    try:
        image_file.stream.seek(0)
        with Image.open(image_file.stream) as source:
            rgb_image = source.convert("RGB")
            image_array = keras_img_to_array(
                rgb_image.resize((224, 224), Image.Resampling.BILINEAR)
            )
    except (UnidentifiedImageError, OSError, ValueError) as exc:
        raise ValueError("Upload bukan file gambar yang valid.") from exc
    model, preprocess_input, _ = MODELS[model_name]
    batch = np.expand_dims(image_array, axis=0)
    batch = preprocess_input(batch)

    with MODEL_LOCKS[model_name]:
        features = model.predict(batch, verbose=0).reshape(-1).astype(np.float32)

    if not np.all(np.isfinite(features)):
        raise ValueError("Ekstraksi fitur menghasilkan nilai yang tidak valid.")
    expected_dimension = int(model.output_shape[-1])
    if features.size != expected_dimension:
        raise RuntimeError(
            f"Dimensi fitur {features.size} tidak sesuai dengan model "
            f"({expected_dimension})."
        )
    return np.ascontiguousarray(features.reshape(1, -1), dtype=np.float32)


def _uploaded_image():
    image_file = request.files.get("image")
    if image_file is None or not image_file.filename:
        raise ValueError("File gambar wajib dikirim dengan field 'image'.")
    return image_file
@app.get("/health")
def health():
    with INDEX_LOCKS["resnet"]:
        resnet_count = int(INDEXES["resnet"].ntotal)
    with INDEX_LOCKS["mobilenet"]:
        mobilenet_count = int(INDEXES["mobilenet"].ntotal)
    return jsonify({
        "status": "ok",
        "indexes": {"resnet": resnet_count, "mobilenet": mobilenet_count},
        "index_dir": str(FAISS_DIR),
    })

@app.post("/index")
def index_image():
    try:
        model_name = _parse_model(request.form.get("model"))
        image_id = _parse_positive_int(request.form.get("image_id"), "image_id")
        image_file = _uploaded_image()
        vector = _extract_features(image_file, model_name)

        with INDEX_LOCKS[model_name]:
            index = INDEXES[model_name]
            # IndexIDMap does not have upsert. Remove an existing ID first so an
            # image can safely be re-indexed without duplicate vectors.
            existing_id = np.asarray([image_id], dtype=np.int64)
            index.remove_ids(existing_id)
            index.add_with_ids(vector, existing_id)
            _save_index(model_name)
            count = int(index.ntotal)

        return jsonify({
            "status": "success",
            "message": f"image_id {image_id} berhasil di-index.",
            "image_id": image_id,
            "model_used": model_name,
            "indexed_count": count,
        }), 200
    except ValueError as exc:
        return jsonify({"status": "error", "message": str(exc)}), 400
    except Exception as exc:
        app.logger.exception("Gagal meng-index gambar")
        return jsonify({"status": "error", "message": str(exc)}), 500
@app.post("/search")
def search_image():
    try:
        model_name = _parse_model(request.form.get("model"))
        top_k = _parse_positive_int(request.form.get("top_k", "5"), "top_k")
        image_file = _uploaded_image()
        query_vector = _extract_features(image_file, model_name)

        with INDEX_LOCKS[model_name]:
            index = INDEXES[model_name]
            if index.ntotal == 0:
                return jsonify({
                    "status": "success",
                    "latency_ms": 0.0,
                    "model_used": model_name,
                    "results": [],
                }), 200
            requested_k = min(top_k, int(index.ntotal))
            # Time only the FAISS operation: feature extraction, resizing, and
            # waiting to acquire the index lock are excluded from this metric.
            started_at = time.perf_counter()
            distances, ids = index.search(query_vector, requested_k)
            latency_ms = (time.perf_counter() - started_at) * 1000.0
        results = [
            {"image_id": int(image_id), "distance": float(distance)}
            for image_id, distance in zip(ids[0], distances[0])
            if int(image_id) >= 0 and np.isfinite(distance)
        ]
        return jsonify({
            "status": "success",
            "latency_ms": round(latency_ms, 4),
            "model_used": model_name,
            "results": results,
        }), 200
    except ValueError as exc:
        return jsonify({"status": "error", "message": str(exc)}), 400
    except Exception as exc:
        app.logger.exception("Gagal mencari gambar")
        return jsonify({"status": "error", "message": str(exc)}), 500
@app.post("/delete")
def delete_image():
    """Remove one image vector; useful when a sparepart_images row is deleted."""
    try:
        model_name = _parse_model(request.form.get("model"))
        image_id = _parse_positive_int(request.form.get("image_id"), "image_id")
        with INDEX_LOCKS[model_name]:
            INDEXES[model_name].remove_ids(np.asarray([image_id], dtype=np.int64))
            _save_index(model_name)
            count = int(INDEXES[model_name].ntotal)
        return jsonify({
            "status": "success",
            "image_id": image_id,
            "model_used": model_name,
            "indexed_count": count,
        }), 200
    except ValueError as exc:
        return jsonify({"status": "error", "message": str(exc)}), 400
    except Exception as exc:
        app.logger.exception("Gagal menghapus vector gambar")
        return jsonify({"status": "error", "message": str(exc)}), 500
@app.errorhandler(413)
def request_too_large(_error):
    return jsonify({"status": "error", "message": "Ukuran upload maksimal 16 MiB."}), 413
if __name__ == "__main__":
    # Localhost only, matching the current Laravel-to-Python deployment pattern.
    app.run(host="127.0.0.1", port=5005, threaded=True, debug=False)
