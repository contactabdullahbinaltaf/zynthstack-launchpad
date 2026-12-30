@echo off
cd /d "%~dp0"
if exist "%~dp0ZynthStack.exe" (
    start "" "%~dp0ZynthStack.exe"
) else if exist "%~dp0launch_hub.vbs" (
    start "" wscript.exe "%~dp0launch_hub.vbs"
) else (
    start "" http://localhost/zynth/
)
