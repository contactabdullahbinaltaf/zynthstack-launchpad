On Error Resume Next
Set WshShell = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")

' Get current script directory dynamically
currDir = fso.GetParentFolderName(WScript.ScriptFullName)

' 1. Start servers silently in background
If fso.FileExists(currDir & "\start_silent.vbs") Then
    WshShell.Run "wscript.exe """ & currDir & "\start_silent.vbs""", 0, False
ElseIf fso.FileExists(currDir & "\scripts\start_silent.vbs") Then
    WshShell.Run "wscript.exe """ & currDir & "\scripts\start_silent.vbs""", 0, False
End If

' 2. Target ZynthStack Launchpad URL
targetUrl = "http://localhost/zynth/"
If fso.FileExists(currDir & "\config.json") Then
    Set re = New RegExp
    re.Pattern = """HubUrl""\s*:\s*""([^""]+)"""
    Set found = re.Execute(fso.OpenTextFile(currDir & "\config.json", 1).ReadAll)
    If found.Count > 0 Then targetUrl = found(0).SubMatches(0)
End If

' 3. Wait for the server to be 100% ready before opening the browser window (prevents ERR_CONNECTION_REFUSED)
Set xmlHttp = CreateObject("MSXML2.ServerXMLHTTP.6.0")
If xmlHttp Is Nothing Then Set xmlHttp = CreateObject("MSXML2.ServerXMLHTTP")

For i = 1 To 60
    On Error Resume Next
    xmlHttp.Open "GET", targetUrl, False
    xmlHttp.Send
    If Err.Number = 0 Then
        If xmlHttp.Status >= 200 And xmlHttp.Status < 400 Then
            Exit For
        End If
    End If
    On Error Goto 0
    WScript.Sleep 250
Next

WScript.Sleep 250

' 4. Instant launch: Prefer ZynthStack.exe (custom borderless host), fallback to browser app mode
zynthExe = currDir & "\ZynthStack.exe"
If fso.FileExists(zynthExe) Then
    WshShell.Run """" & zynthExe & """", 1, False
Else
    chromePath = "C:\Program Files\Google\Chrome\Application\chrome.exe"
    If Not fso.FileExists(chromePath) Then
        chromePath = "C:\Program Files (x86)\Google\Chrome\Application\chrome.exe"
    End If

    edgePath = "C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe"
    If Not fso.FileExists(edgePath) Then
        edgePath = "C:\Program Files\Microsoft\Edge\Application\msedge.exe"
    End If

    If fso.FileExists(chromePath) Then
        WshShell.Run """" & chromePath & """ --new-window --app=" & targetUrl, 1, False
    ElseIf fso.FileExists(edgePath) Then
        WshShell.Run """" & edgePath & """ --new-window --app=" & targetUrl, 1, False
    Else
        WshShell.Run targetUrl, 1, False
    End If
End If
