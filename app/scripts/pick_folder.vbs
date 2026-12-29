Set ws = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")
scriptDir = fso.GetParentFolderName(WScript.ScriptFullName)
ws.Run "wscript.exe //Nologo """ & scriptDir & "\focus_picker.vbs""", 0, False
Set sh = CreateObject("Shell.Application")
Set folder = sh.BrowseForFolder(0, "Select Local Backup Destination Folder", &H51)
If Not folder Is Nothing Then
    WScript.Echo folder.Self.Path
End If
