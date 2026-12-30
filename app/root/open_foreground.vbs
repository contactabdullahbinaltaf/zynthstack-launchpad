Set WshShell = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")
Set shellApp = CreateObject("Shell.Application")

If WScript.Arguments.Count < 2 Then WScript.Quit

appType = LCase(WScript.Arguments(0))
target = WScript.Arguments(1)

' Ensure target directory exists if it is not a file
If Not fso.FolderExists(target) And Not fso.FileExists(target) Then
    On Error Resume Next
    fso.CreateFolder(target)
    On Error Goto 0
End If

If appType = "explorer" Then
    ' Delegate directly to the interactive Windows Desktop Shell (explorer.exe COM server)
    ' so the new File Explorer window always opens in the foreground on top of ZynthStack Launchpad!
    On Error Resume Next
    shellApp.Open target
    If Err.Number <> 0 Then
        WshShell.Run "explorer.exe /n,""" & target & """", 1, False
    End If
    On Error Goto 0
ElseIf appType = "code" Then
    localAppData = WshShell.ExpandEnvironmentStrings("%LOCALAPPDATA%")
    progFiles = WshShell.ExpandEnvironmentStrings("%ProgramFiles%")
    
    codeExe = ""
    If fso.FileExists(localAppData & "\Programs\Microsoft VS Code\Code.exe") Then
        codeExe = localAppData & "\Programs\Microsoft VS Code\Code.exe"
    ElseIf fso.FileExists(progFiles & "\Microsoft VS Code\Code.exe") Then
        codeExe = progFiles & "\Microsoft VS Code\Code.exe"
    ElseIf fso.FileExists(localAppData & "\Programs\cursor\Cursor.exe") Then
        codeExe = localAppData & "\Programs\cursor\Cursor.exe"
    ElseIf fso.FileExists(localAppData & "\Programs\Antigravity\Antigravity.exe") Then
        codeExe = localAppData & "\Programs\Antigravity\Antigravity.exe"
    End If

    On Error Resume Next
    If Len(codeExe) > 0 Then
        shellApp.ShellExecute codeExe, """" & target & """", target, "open", 1
        If Err.Number <> 0 Then
            WshShell.Run """" & codeExe & """ """ & target & """", 1, False
        End If
    Else
        shellApp.ShellExecute "code.cmd", """" & target & """", target, "open", 1
    End If
    On Error Goto 0
End If
