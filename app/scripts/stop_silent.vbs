On Error Resume Next
Set WshShell = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")
scriptDir = fso.GetParentFolderName(WScript.ScriptFullName)

serverDir = scriptDir
If Not fso.FolderExists(serverDir & "\mysql") Then
    parentDir = fso.GetParentFolderName(scriptDir)
    If fso.FolderExists(parentDir & "\mysql") Then
        serverDir = parentDir
    End If
End If

' 1. Snapshot currently running ZynthStack Launchpad PIDs BEFORE stopping so we never kill a newly launched instance
Set objWMIService = GetObject("winmgmts:\\.\root\cimv2")
Set colProcesses = objWMIService.ExecQuery("Select ProcessId, Name, ExecutablePath from Win32_Process Where Name = 'httpd.exe' or Name = 'mysqld.exe' or Name = 'ZynthStack.exe'")
Dim pidsToKill()
ReDim pidsToKill(-1)
isMysqlRunning = False

For Each objProcess In colProcesses
    If Not IsNull(objProcess.ExecutablePath) Then
        If InStr(1, objProcess.ExecutablePath, serverDir & "\", 1) = 1 Then
            ReDim Preserve pidsToKill(UBound(pidsToKill) + 1)
            pidsToKill(UBound(pidsToKill)) = objProcess.ProcessId
            If LCase(objProcess.Name) = "mysqld.exe" Then
                isMysqlRunning = True
            End If
        End If
    End If
Next

' 2. Briefly signal tray launcher to dispose its tray icon, then IMMEDIATELY remove stop.flag
flagFile = serverDir & "\stop.flag"
Set f = fso.CreateTextFile(flagFile, True)
If Err.Number = 0 Then
    f.Write "stop"
    f.Close
End If
WScript.Sleep 250
If fso.FileExists(flagFile) Then
    fso.DeleteFile flagFile, True
End If

dbPort = "3306"
If fso.FileExists(serverDir & "\config.json") Then
    Set re = New RegExp
    re.Pattern = """MysqlPort""\s*:\s*(\d+)"
    Set found = re.Execute(fso.OpenTextFile(serverDir & "\config.json", 1).ReadAll)
    If found.Count > 0 Then dbPort = found(0).SubMatches(0)
End If

' 3. Gracefully shutdown MySQL/MariaDB ONLY if it is currently running (with 1s timeout)
mysqlAdmin = serverDir & "\mysql\bin\mysqladmin.exe"
If isMysqlRunning And fso.FileExists(mysqlAdmin) Then
    WshShell.Run chr(34) & mysqlAdmin & chr(34) & " --no-defaults -h 127.0.0.1 -P " & dbPort & " --connect-timeout=3 -u root shutdown", 0, True
End If

' 4. Terminate ONLY the snapshot PIDs that were running when stop was clicked
For Each pid In pidsToKill
    WshShell.Run "taskkill /F /PID " & pid, 0, True
Next

' 5. Ensure stop.flag and stale pid files are completely removed
If fso.FileExists(flagFile) Then
    fso.DeleteFile flagFile, True
End If

If fso.FolderExists(serverDir & "\mysql\data") Then
    Set dataFolder = fso.GetFolder(serverDir & "\mysql\data")
    For Each f In dataFolder.Files
        If LCase(fso.GetExtensionName(f.Name)) = "pid" Then
            fso.DeleteFile f.Path, True
        End If
    Next
End If

If fso.FileExists(serverDir & "\apache\logs\httpd.pid") Then
    fso.DeleteFile serverDir & "\apache\logs\httpd.pid", True
End If
