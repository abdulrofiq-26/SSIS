@echo off
REM ============================================================
REM  Start Python FAISS Service (CBIR) untuk SSIS
REM  Menjalankan Flask service dengan index ResNet50 dan MobileNetV3.
REM  Biarkan jendela ini tetap terbuka selama aplikasi dipakai.
REM ============================================================
cd /d "%~dp0.."
echo [SSIS] Memulai Python FAISS Service di http://127.0.0.1:5005 ...
echo [SSIS] Memuat kedua model, mohon tunggu saat service dimulai...
"venv-tf\Scripts\python.exe" "scripts\faiss_service.py"
if errorlevel 1 (
  echo [SSIS] FAISS service exited with an error. Check the Python output above.
  pause
)
pause