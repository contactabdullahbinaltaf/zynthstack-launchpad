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

' Ensure any leftover stop flag is cleared
flagFile = serverDir & "\stop.flag"
If fso.FileExists(flagFile) Then
    fso.DeleteFile flagFile, True
End If

Set objWMIService = GetObject("winmgmts:\\.\root\cimv2")

' 1. Start MariaDB / MySQL if ZynthStack Launchpad's own instance is not running
mysqlExe = serverDir & "\mysql\bin\mysqld.exe"
myIni = serverDir & "\mysql\bin\my.ini"
If Not fso.FileExists(myIni) Then
    myIni = serverDir & "\mysql\my.ini"
End If

If fso.FileExists(serverDir & "\ZynthStack.exe") And fso.FileExists(mysqlExe) Then
    ' it checks the port and really waits for the database
    WshShell.Run chr(34) & serverDir & "\ZynthStack.exe" & chr(34) & " --db start", 0, False
ElseIf fso.FileExists(mysqlExe) Then
    isMysqlRunning = False
    Set colItems = objWMIService.ExecQuery("Select ProcessId, ExecutablePath from Win32_Process Where Name = 'mysqld.exe'")
    For Each obj In colItems
        If Not IsNull(obj.ExecutablePath) Then
            If InStr(1, obj.ExecutablePath, serverDir & "\", 1) = 1 Then
                isMysqlRunning = True
                Exit For
            End If
        End If
    Next

    If Not isMysqlRunning Then
        ' Clean up stale pid files in mysql data folder
        If fso.FolderExists(serverDir & "\mysql\data") Then
            Set dataFolder = fso.GetFolder(serverDir & "\mysql\data")
            For Each f In dataFolder.Files
                If LCase(fso.GetExtensionName(f.Name)) = "pid" Then
                    fso.DeleteFile f.Path, True
                End If
            Next
        End If
        If fso.FolderExists(serverDir & "\mysql") Then
            WshShell.CurrentDirectory = serverDir & "\mysql"
        End If
        WshShell.Run chr(34) & mysqlExe & chr(34) & " --defaults-file=" & chr(34) & myIni & chr(34), 0, False
    End If
End If

' 2. Start Apache if ZynthStack Launchpad's own instance is not running
httpdExe = serverDir & "\apache\bin\httpd.exe"
' Without this folder PHP stops Apache when another program with the same PHP is running
If Not fso.FolderExists(serverDir & "\temp") Then fso.CreateFolder serverDir & "\temp"
If Not fso.FolderExists(serverDir & "\temp\opcache_cache") Then fso.CreateFolder serverDir & "\temp\opcache_cache"
If fso.FileExists(httpdExe) Then
    isApacheRunning = False
    Set colItems = objWMIService.ExecQuery("Select ProcessId, ExecutablePath from Win32_Process Where Name = 'httpd.exe'")
    For Each obj In colItems
        If Not IsNull(obj.ExecutablePath) Then
            If InStr(1, obj.ExecutablePath, serverDir & "\", 1) = 1 Then
                isApacheRunning = True
                Exit For
            End If
        End If
    Next

    If Not isApacheRunning Then
        If fso.FileExists(serverDir & "\apache\logs\httpd.pid") Then
            fso.DeleteFile serverDir & "\apache\logs\httpd.pid", True
        End If
        If fso.FolderExists(serverDir & "\apache") Then
            WshShell.CurrentDirectory = serverDir & "\apache"
        End If
        apacheDir = Replace(serverDir & "\apache", "\", "/")
        WshShell.Run chr(34) & httpdExe & chr(34) & " -d " & chr(34) & apacheDir & chr(34), 0, False
    End If
End If

' 3. Pre-warm WordPress sites in the background (waits for Apache itself; exits if already running)
phpExe = serverDir & "\php\php.exe"
warmScript = serverDir & "\scripts\zynth_warmup.php"
If fso.FileExists(phpExe) And fso.FileExists(warmScript) Then
    WshShell.Run chr(34) & phpExe & chr(34) & " -n " & chr(34) & warmScript & chr(34), 0, False
End If
