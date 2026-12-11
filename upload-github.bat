@echo off
chcp 65001 >nul
setlocal EnableDelayedExpansion

cd /d "%~dp0"

set "GIT_USER=Pnote79"
set "GIT_EMAIL=pnotesastradmaja@gmail.com"
set "REMOTE_URL=https://github.com/Pnote79/DOTWiFi-Mult.git"
set "VER_FILE=config\version.php"

echo ============================================================
echo   DOiTWiFi RELEASE ^& SYNC KE GITHUB (AUTO-VERSIONING)
echo ============================================================
echo.

where git >nul 2>&1
if errorlevel 1 (
    echo [ERROR] Git belum terinstal atau belum masuk PATH Windows.
    pause
    exit /b 1
)

if not exist ".git" (
    echo [INFO] Menginisialisasi repository Git baru...
    git init
    if errorlevel 1 goto :fail
    git branch -M main
)

git config user.name "%GIT_USER%"
git config user.email "%GIT_EMAIL%"

git remote get-url origin >nul 2>&1
if errorlevel 1 (
    echo [INFO] Menambahkan remote origin...
    git remote add origin "%REMOTE_URL%"
    if errorlevel 1 goto :fail
) else (
    git remote set-url origin "%REMOTE_URL%"
)

echo [INFO] Memastikan coffee_check diabaikan di .gitignore...
if not exist ".gitignore" type nul > ".gitignore"

findstr /x /c:"coffee_check" ".gitignore" >nul 2>&1
if errorlevel 1 (
    echo coffee_check>> ".gitignore"
    echo **/coffee_check>> ".gitignore"
    echo coffee_check.*>> ".gitignore"
    echo **/coffee_check.*>> ".gitignore"
)

REM Lepas pelacakan semua file bernama coffee_check* dari GitHub (file lokal tetap aman)
for /f "delims=" %%F in ('git ls-files "*coffee_check*" 2^>nul') do (
    echo [INFO] Menghapus %%F dari GitHub tanpa menghapus file lokal...
    git rm --cached --ignore-unmatch "%%F" >nul 2>&1
)

REM ============================================================
REM  BACA VERSI SAAT INI DARI config\version.php (PURE CMD)
REM ============================================================
set "CUR_VER=2.4.0"
if exist "%VER_FILE%" (
    for /f "tokens=4 delims='" %%V in ('findstr /i /c:"'version'" "%VER_FILE%"') do (
        set "CUR_VER=%%V"
    )
)

set "MAJ=2"
set "MIN=4"
set "PAT=0"
for /f "tokens=1,2,3 delims=." %%a in ("%CUR_VER%") do (
    if not "%%a"=="" set "MAJ=%%a"
    if not "%%b"=="" set "MIN=%%b"
    if not "%%c"=="" set "PAT=%%c"
)
set /a NEXT_PAT=PAT+1
set /a NEXT_MIN=MIN+1
set /a NEXT_MAJ=MAJ+1

set "VER_PATCH=%MAJ%.%MIN%.%NEXT_PAT%"
set "VER_MINOR=%MAJ%.%NEXT_MIN%.0"
set "VER_MAJOR=%NEXT_MAJ%.0.0"

echo.
echo   Versi Saat Ini : v%CUR_VER%
echo   ----------------------------------------------------------
echo   [1] PATCH  : v%CUR_VER% -^> v%VER_PATCH%  ^(Fix bug / optimasi^)
echo   [2] MINOR  : v%CUR_VER% -^> v%VER_MINOR%  ^(Tambah fitur baru^)
echo   [3] MAJOR  : v%CUR_VER% -^> v%VER_MAJOR%  ^(Perubahan besar^)
echo   [4] TETAP  : v%CUR_VER%  ^(Sync tanpa naik versi^)
echo   [5] CUSTOM : Ketik nomor versi sendiri ^(mis. 2.5.0^)
echo   ----------------------------------------------------------
set "VER_CHOICE="
set /p "VER_CHOICE=Pilih jenis rilis [1-5, default 1]: "
if "%VER_CHOICE%"=="" set "VER_CHOICE=1"

set "NEW_VER=%VER_PATCH%"
if "%VER_CHOICE%"=="2" set "NEW_VER=%VER_MINOR%"
if "%VER_CHOICE%"=="3" set "NEW_VER=%VER_MAJOR%"
if "%VER_CHOICE%"=="4" set "NEW_VER=%CUR_VER%"
if not "%VER_CHOICE%"=="5" goto :after_custom
set "CUSTOM_VER="
set /p "CUSTOM_VER=Masukkan versi baru [format X.Y.Z, tanpa huruf v]: "
if not "!CUSTOM_VER!"=="" set "NEW_VER=!CUSTOM_VER!"
:after_custom

echo.
set "RELEASE_NOTE="
set /p "RELEASE_NOTE=Catatan rilis singkat (mis. Tambah fitur X / Fix Y): "
if "%RELEASE_NOTE%"=="" set "RELEASE_NOTE=Pembaruan sistem v%NEW_VER%"

if "%VER_CHOICE%"=="4" goto :skip_ver_write

echo [INFO] Memperbarui %VER_FILE% menjadi v%NEW_VER%...
set "REL_DATE="
for /f %%D in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd" 2^>nul') do set "REL_DATE=%%D"
if "%REL_DATE%"=="" set "REL_DATE=2026-12-09"
set "SAFE_NOTE=!RELEASE_NOTE:'=!"

(
    echo ^<?php
    echo declare^(strict_types=1^);
    echo.
    echo return [
    echo     'version'     =^> '%NEW_VER%',
    echo     'codename'    =^> 'Pro Edition',
    echo     'released_at' =^> '%REL_DATE%',
    echo     'changelog'   =^> '!SAFE_NOTE!',
    echo ];
) > "%VER_FILE%"

:skip_ver_write
echo [INFO] Memeriksa pembaruan metadata remote...
git fetch origin main >nul 2>&1

echo [INFO] Menyinkronkan file baru, file diubah, dan penghapusan file lokal...
git add -A
if errorlevel 1 goto :fail

git diff --cached --quiet
if not errorlevel 1 (
    echo [INFO] Tidak ada perubahan baru untuk di-commit.
    goto :push_step
)

echo.
echo [DAFTAR PERUBAHAN YANG AKAN DI-UPLOAD]
git status -s
echo.

set "COMMIT_MSG=v%NEW_VER% - %RELEASE_NOTE%"
echo [INFO] Commit: %COMMIT_MSG%
git commit -m "%COMMIT_MSG%"
if errorlevel 1 goto :fail

if not "%VER_CHOICE%"=="4" (
    echo [INFO] Membuat Git Tag v%NEW_VER%...
    git tag -f "v%NEW_VER%" -m "%COMMIT_MSG%" >nul 2>&1
)

:push_step
echo [INFO] Mengunggah ke GitHub (origin main + tags)...
git push -u origin main
if errorlevel 1 goto :fail
git push origin --tags --force >nul 2>&1

echo.
echo [SUKSES] Rilis v%NEW_VER% berhasil diunggah ke GitHub!
pause
exit /b 0

:fail
echo.
echo [GAGAL] Terjadi error pada proses Git. Periksa pesan error di atas.
echo Tips: Jika push ditolak karena riwayat commit berbeda, jalankan: git push -u origin main --force-with-lease
pause
exit /b 1
