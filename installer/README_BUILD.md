# ZynthStack Launchpad 2.6 Enterprise — Standalone Installer Build

This directory (`C:\Orion_Studio\Sharezynthstudio`) contains the compiler and distribution pipeline for **ZynthStack Launchpad 2.6 Enterprise**.

## Files
- `ZynthInstaller.cs`: Graphical Windows installer with the mandatory scroll-gated **Terms and Conditions** screen (`Version 2.6.0 • Effective December 2026`), directory picker, automatic port allocation (`80`/`8080+` HTTP, `3306`/`3307+` MySQL), and self-contained runtime extraction.
- `build_installer.ps1`: Stages a clean copy of Apache, PHP 8.2, MariaDB/MySQL, phpMyAdmin, and `htdocs/zynth` (without modifying the source installation in `C:\Orion_Studio`), compresses it into `zynth_payload.zip`, and compiles `ZynthStack_Launchpad_v2.6.0_Setup.exe` (the old `ZynthStack_v2.5_Enterprise_Setup.exe` is kept beside it) via `.NET Framework csc.exe`.

## Rebuild Command
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File "C:\Orion_Studio\Sharezynthstudio\build_installer.ps1"
```
