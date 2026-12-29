# ZynthStack Launchpad - Intelligent Standalone Setup Wizard
# High-Performance Local Environment & Publishing Suite

param(
    [string]$BaseDir = (Split-Path -Parent $PSScriptRoot)
)

[System.Reflection.Assembly]::LoadWithPartialName("System.Windows.Forms") | Out-Null
[System.Reflection.Assembly]::LoadWithPartialName("System.Drawing") | Out-Null

$script:SelectedHubPath = "C:\Orion_Studio"

# Create GUI Dialog
$form = New-Object System.Windows.Forms.Form
$form.Text = "ZynthStack Launchpad - Setup Wizard"
$form.Size = New-Object System.Drawing.Size(560, 440)
$form.StartPosition = "CenterScreen"
$form.FormBorderStyle = "FixedDialog"
$form.MaximizeBox = $false
$form.BackColor = [System.Drawing.Color]::FromArgb(15, 23, 42)
$form.ForeColor = [System.Drawing.Color]::White
$form.RightToLeft = [System.Windows.Forms.RightToLeft]::No

# Header Title
$lblTitle = New-Object System.Windows.Forms.Label
$lblTitle.Text = "ZynthStack Launchpad"
$lblTitle.Font = New-Object System.Drawing.Font("Segoe UI", 18, [System.Drawing.FontStyle]::Bold)
$lblTitle.ForeColor = [System.Drawing.Color]::FromArgb(0, 240, 255)
$lblTitle.Location = New-Object System.Drawing.Point(30, 20)
$lblTitle.Size = New-Object System.Drawing.Size(480, 40)
$lblTitle.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
$form.Controls.Add($lblTitle)

# Subtitle
$lblSub = New-Object System.Windows.Forms.Label
$lblSub.Text = "High-Performance Local Environment & Publishing Suite"
$lblSub.Font = New-Object System.Drawing.Font("Segoe UI", 10)
$lblSub.ForeColor = [System.Drawing.Color]::FromArgb(148, 163, 184)
$lblSub.Location = New-Object System.Drawing.Point(30, 65)
$lblSub.Size = New-Object System.Drawing.Size(480, 25)
$lblSub.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
$form.Controls.Add($lblSub)

# Group Box: Installation Path
$grp = New-Object System.Windows.Forms.GroupBox
$grp.Text = " Installation Destination "
$grp.Font = New-Object System.Drawing.Font("Segoe UI", 10, [System.Drawing.FontStyle]::Bold)
$grp.ForeColor = [System.Drawing.Color]::FromArgb(0, 240, 255)
$grp.Location = New-Object System.Drawing.Point(30, 105)
$grp.Size = New-Object System.Drawing.Size(480, 185)
$form.Controls.Add($grp)

$lblInfo = New-Object System.Windows.Forms.Label
$lblInfo.Text = "This suite includes Apache 2.4, MariaDB 10.4, PHP 8.2, and phpMyAdmin. Completely self-contained and standalone."
$lblInfo.Font = New-Object System.Drawing.Font("Segoe UI", 9.5)
$lblInfo.ForeColor = [System.Drawing.Color]::White
$lblInfo.Location = New-Object System.Drawing.Point(20, 30)
$lblInfo.Size = New-Object System.Drawing.Size(440, 45)
$grp.Controls.Add($lblInfo)

# Path Input Box
$txtPath = New-Object System.Windows.Forms.TextBox
$txtPath.Location = New-Object System.Drawing.Point(20, 85)
$txtPath.Size = New-Object System.Drawing.Size(340, 26)
$txtPath.Font = New-Object System.Drawing.Font("Segoe UI", 9.5)
$txtPath.Text = $script:SelectedHubPath
$grp.Controls.Add($txtPath)

# Browse Button
$btnBrowse = New-Object System.Windows.Forms.Button
$btnBrowse.Text = "Browse..."
$btnBrowse.Location = New-Object System.Drawing.Point(370, 84)
$btnBrowse.Size = New-Object System.Drawing.Size(90, 28)
$btnBrowse.BackColor = [System.Drawing.Color]::FromArgb(30, 41, 59)
$btnBrowse.ForeColor = [System.Drawing.Color]::White
$btnBrowse.FlatStyle = [System.Windows.Forms.FlatStyle]::Flat
$btnBrowse.Font = New-Object System.Drawing.Font("Segoe UI", 9)
$btnBrowse.Add_Click({
    $dlg = New-Object System.Windows.Forms.FolderBrowserDialog
    $dlg.Description = "Select ZynthStack Launchpad installation folder"
    $dlg.SelectedPath = $txtPath.Text
    if ($dlg.ShowDialog() -eq [System.Windows.Forms.DialogResult]::OK) {
        $txtPath.Text = $dlg.SelectedPath
    }
})
$grp.Controls.Add($btnBrowse)

# Features checklist label
$lblFeat = New-Object System.Windows.Forms.Label
$lblFeat.Text = "✓ Fast Setup  |  ✓ Desktop Shortcuts  |  ✓ Standalone Runtime  |  ✓ Zero Dependencies"
$lblFeat.Font = New-Object System.Drawing.Font("Segoe UI", 8.5)
$lblFeat.ForeColor = [System.Drawing.Color]::FromArgb(52, 211, 153)
$lblFeat.Location = New-Object System.Drawing.Point(20, 135)
$lblFeat.Size = New-Object System.Drawing.Size(440, 30)
$lblFeat.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
$grp.Controls.Add($lblFeat)

# Install Button
$btnInstall = New-Object System.Windows.Forms.Button
$btnInstall.Text = "Install / Setup ZynthStack Launchpad"
$btnInstall.Font = New-Object System.Drawing.Font("Segoe UI", 11, [System.Drawing.FontStyle]::Bold)
$btnInstall.Size = New-Object System.Drawing.Size(320, 45)
$btnInstall.Location = New-Object System.Drawing.Point(120, 310)
$btnInstall.BackColor = [System.Drawing.Color]::FromArgb(37, 99, 235)
$btnInstall.ForeColor = [System.Drawing.Color]::White
$btnInstall.FlatStyle = [System.Windows.Forms.FlatStyle]::Flat
$btnInstall.Cursor = [System.Windows.Forms.Cursors]::Hand
$btnInstall.Add_Click({
    $script:SelectedHubPath = $txtPath.Text.Trim()
    $form.DialogResult = [System.Windows.Forms.DialogResult]::OK
    $form.Close()
})
$form.Controls.Add($btnInstall)

$res = $form.ShowDialog()
if ($res -ne [System.Windows.Forms.DialogResult]::OK) {
    Write-Host "Setup cancelled."
    exit 0
}

$targetHub = $script:SelectedHubPath
Write-Host "Orion Studio Target: $targetHub"

# Step 1: Ensure directory structure
if (-not (Test-Path "$targetHub\apache")) {
    Write-Host "Configuring server files: $targetHub"
    if (Test-Path Join-Path (Get-Item $PSScriptRoot).Parent.FullName "apache") {
        Copy-Item -Path Join-Path (Get-Item $PSScriptRoot).Parent.FullName "*" -Destination $targetHub -Recurse -Force
    }
}

# Step 2: Ensure htdocs exists
$htdocsDir = "$targetHub\htdocs"
if (-not (Test-Path $htdocsDir)) {
    New-Item -ItemType Directory -Path $htdocsDir -Force | Out-Null
}

# Step 3: Deploy Dashboard & Assets to htdocs\orion
$orionDir = "$htdocsDir\orion"
if (-not (Test-Path $orionDir)) {
    New-Item -ItemType Directory -Path $orionDir -Force | Out-Null
}

# Step 4: Save config.json in ZynthStack Launchpad
$config = [ordered]@{
    ProductName = "ZynthStack Launchpad"
    ProductDescription = "ZynthStack Launchpad | Local server for WordPress and PHP. One click to a running site."
    AppIdentifier = "com.zynthstack.desktop"
    Version = "2.5.0"
    ServerRoot = $targetHub
    HubUrl = "http://localhost/orion/"
    Engine = "Launchpad Engine 2.6"
    Runtime = "Launchpad Runtime (Apache 2.4, MariaDB 10.4, PHP 8.2)"
    Standalone = $true
    Copyright = "Copyright © 2026 ZynthStack. All rights reserved."
    InstalledAt = (Get-Date).ToString("yyyy-MM-dd HH:mm:ss")
}
$config | ConvertTo-Json | Set-Content -Path "$targetHub\config.json" -Encoding UTF8

# Step 5: Create Desktop Shortcuts
$wsh = New-Object -ComObject WScript.Shell
$desktop = [Environment]::GetFolderPath('Desktop')

$s1 = $wsh.CreateShortcut("$desktop\ZynthStack Launchpad.lnk")
$s1.TargetPath = "$targetHub\OrionStudio.exe"
$s1.WorkingDirectory = "$targetHub"
$s1.IconLocation = "$targetHub\app.ico,0"
$s1.Description = "Launch ZynthStack Launchpad"
$s1.Save()

$s2 = $wsh.CreateShortcut("$desktop\Stop ZynthStack Launchpad.lnk")
$s2.TargetPath = "wscript.exe"
$s2.Arguments = """$targetHub\stop_silent.vbs"""
$s2.WorkingDirectory = "$targetHub"
$s2.IconLocation = "$targetHub\app.ico,0"
$s2.Description = "Stop ZynthStack Launchpad Services"
$s2.Save()

Write-Host "Setup completed successfully! Launching ZynthStack Launchpad..."
Start-Process "$targetHub\OrionStudio.exe"
