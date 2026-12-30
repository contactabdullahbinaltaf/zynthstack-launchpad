# Building the Launchpad installer

Everything is built from this workspace. The build never reads or writes the installed program on this PC.

| File | What it is |
|---|---|
| `ZynthInstaller.cs` | The installer: `Engine` does the work, `SetupWindow` is the window (WPF, look of zynthstack.com) |
| `build_installer.ps1` | Puts the parts together and compiles them |
| `runtime\zynth_runtime.zip` | Apache 2.4, PHP 8.3, MariaDB 11.4, phpMyAdmin, WordPress and WP-CLI, with a new and empty database |
| `runtime\repair` | One program of MariaDB 10.4.34. The installer closes old database files with it, because 11.4 refuses files of 10.4 that were not closed properly |
| `..\app` | The program itself: dashboard, window program, helper scripts, settings |
| `..\dist` | The finished installer |

The folder `runtime` is not in the public repository, because it is too big for it (about 260 MB). Without it the installer cannot be built. The finished installer is at https://zynthstack.com/launchpad/.

Build it:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\build_installer.ps1
```

Rules:

- The database is always made new. A copied one keeps traces of deleted websites, and those would go to everybody.
- The build stops when it finds crash reports, key files or names of this PC.
- For a new version, change the number in `build_installer.ps1`, `ZynthInstaller.cs`, `ZynthStack.cs`, `index.php` and `LICENSE.md`.
- An update deletes only the list in `ProgramParts`. A new program file outside of these folders must be added there. Never add a folder that can hold something the person made.
- MariaDB must never go back to an older version, or updates cannot open the databases of the users.