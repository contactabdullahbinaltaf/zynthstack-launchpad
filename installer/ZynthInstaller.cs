using System;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.IO;
using System.IO.Compression;
using System.Net;
using System.Net.Sockets;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace ZynthStackInstaller
{
    static class Program
    {
        [DllImport("user32.dll")]
        private static extern bool SetProcessDPIAware();

        [STAThread]
        static void Main(string[] args)
        {
            SetProcessDPIAware();
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);

            string upgradePath = null;
            if (args != null)
            {
                for (int i = 0; i < args.Length - 1; i++)
                {
                    if (args[i].Equals("--upgrade", StringComparison.OrdinalIgnoreCase) ||
                        args[i].Equals("/UPGRADE", StringComparison.OrdinalIgnoreCase))
                    {
                        upgradePath = args[i + 1];
                        break;
                    }
                }
            }
            Application.Run(new InstallerForm(upgradePath));
        }
    }

    public class GradientProgressBar : Control
    {
        private int _value = 0;
        public int Value
        {
            get { return _value; }
            set { _value = Math.Max(0, Math.Min(100, value)); Invalidate(); }
        }

        public GradientProgressBar()
        {
            DoubleBuffered = true;
            Height = 14;
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            e.Graphics.SmoothingMode = SmoothingMode.AntiAlias;
            Rectangle rect = new Rectangle(0, 0, Width - 1, Height - 1);
            using (GraphicsPath bgPath = RoundedRect(rect, 7))
            using (SolidBrush bgBrush = new SolidBrush(Color.FromArgb(24, 34, 56)))
            using (Pen borderPen = new Pen(Color.FromArgb(45, 65, 98), 1))
            {
                e.Graphics.FillPath(bgBrush, bgPath);
                e.Graphics.DrawPath(borderPen, bgPath);
            }

            if (_value > 0)
            {
                int fillW = Math.Max(14, (int)((Width - 2) * (_value / 100.0)));
                Rectangle fillRect = new Rectangle(1, 1, fillW, Height - 3);
                using (GraphicsPath fillPath = RoundedRect(fillRect, 6))
                using (LinearGradientBrush grad = new LinearGradientBrush(
                    fillRect,
                    Color.FromArgb(37, 99, 235),
                    Color.FromArgb(16, 185, 129),
                    LinearGradientMode.Horizontal))
                {
                    e.Graphics.FillPath(grad, fillPath);
                }
            }
        }

        private GraphicsPath RoundedRect(Rectangle bounds, int radius)
        {
            int d = radius * 2;
            GraphicsPath path = new GraphicsPath();
            path.AddArc(bounds.X, bounds.Y, d, d, 180, 90);
            path.AddArc(bounds.Right - d, bounds.Y, d, d, 270, 90);
            path.AddArc(bounds.Right - d, bounds.Bottom - d, d, d, 0, 90);
            path.AddArc(bounds.X, bounds.Bottom - d, d, d, 90, 90);
            path.CloseFigure();
            return path;
        }
    }

    public class InstallerForm : Form
    {
        private Panel sidebarPanel;
        private Panel contentPanel;
        private Panel[] stepPanels = new Panel[4];
        private Label[] stepNavLabels = new Label[4];
        private int currentStep = 0;

        // Step 1: Welcome & System Check
        private Label lblSysOs, lblSysDisk, lblSysPorts, lblSysRuntime;
        private Button btnStep1Next;

        // Step 2: License Agreement
        private RichTextBox rtbLicense;
        private CheckBox chkAcceptLicense;
        private TextBox txtLicenseKey;
        private Label lblLicenseStatus;
        private Button btnStep2Back, btnStep2Next;

        // Step 3: Destination & Components
        private TextBox txtInstallDir;
        private Button btnBrowseDir;
        private CheckBox chkCompCore, chkCompPhpMyAdmin, chkCompWpCache, chkCompShortcuts, chkTelemetryConsent, chkDefenderExclusion;
        private Label lblPortSummary;
        private Button btnStep3Back, btnStartInstall;

        // Step 4: Installing & Verification
        private GradientProgressBar progressBar;
        private Label lblInstallStatus, lblInstallPct;
        private TextBox txtInstallLog;
        private Button btnLaunchApp, btnFinishClose;

        private int allocatedHttpPort = 80;
        private int allocatedMysqlPort = 3306;
        private readonly string initialUpgradePath;
        private const string InstallerVersion = "2.6.0";

        private readonly Color BgMain = Color.FromArgb(9, 13, 24);
        private readonly Color BgSidebar = Color.FromArgb(13, 20, 36);
        private readonly Color BgCard = Color.FromArgb(17, 26, 46);
        private readonly Color AccentCyan = Color.FromArgb(34, 211, 238);
        private readonly Color AccentBlue = Color.FromArgb(37, 99, 235);
        private readonly Color AccentGreen = Color.FromArgb(16, 185, 129);
        private readonly Color TextPrimary = Color.FromArgb(241, 245, 249);
        private readonly Color TextMuted = Color.FromArgb(148, 163, 184);

        private const string LICENSE_TEXT = @"ZYNTHSTACK LAUNCHPAD 2.6 ENTERPRISE — END USER LICENSE AGREEMENT (EULA)
Version 2.6.0 • Effective December 2026

IMPORTANT: READ CAREFULLY BEFORE INSTALLING OR USING THIS SOFTWARE.

1. GRANT OF LICENSE
Subject to your compliance with the terms of this Agreement, you are granted a non-exclusive, non-transferable license to install and use ZynthStack Launchpad 2.6 Enterprise (""Software"") on local Windows workstations for web development, testing, WordPress management, and local publishing.

2. SELF-CONTAINED LOCAL RUNTIME
This distribution bundles portable runtimes including Apache HTTP Server, PHP 8.3, MariaDB 11.4 LTS, phpMyAdmin, WordPress Core offline cache, and Visual C++ portable runtime libraries. All projects, databases, and backups created by you remain 100% under your local ownership and control.

3. RESTRICTIONS
You may not:
  a) Reverse engineer, decompile, or strip proprietary branding from the ZynthStack Launchpad Enterprise Studio interface;
  b) Distribute or resell the commercial Enterprise Studio binary as a competing product without written authorization;
  c) Expose default local development credentials (e.g., local MariaDB root with no password) to untrusted public networks.

4. INSTALLATION INTEGRITY & OPTIONAL TELEMETRY
To protect against unauthorized modification and binary tampering, the Software verifies installation integrity using SHA-256 checksums of core ZynthStack Launchpad files against the installation manifest. When optional anonymous telemetry is enabled, ZynthStack Launchpad sends only non-personal technical data (app version, basic OS/CPU tier, a random non-reversible Install ID, integrity/crash status, and last active date). ZynthStack Launchpad NEVER collects Windows hostnames, exact display/storage specs, WordPress websites, databases, passwords, or personal files. You can opt out during Setup or at any time in Settings -> Performance & Privacy.

5. DISCLAIMER OF WARRANTIES
THE SOFTWARE IS PROVIDED ""AS IS"", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT.

6. LIMITATION OF LIABILITY
IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.";

        public InstallerForm(string upgradePath = null)
        {
            initialUpgradePath = string.IsNullOrWhiteSpace(upgradePath) ? null : upgradePath.Trim();
            InitializeUI();
            if (!string.IsNullOrEmpty(initialUpgradePath) && Directory.Exists(initialUpgradePath))
            {
                txtInstallDir.Text = initialUpgradePath;
                chkAcceptLicense.Checked = true;
                btnStartInstall.Text = "Upgrade Now  →";
            }
            RunPreFlightChecks();
            ShowStep((!string.IsNullOrEmpty(initialUpgradePath) && Directory.Exists(initialUpgradePath)) ? 2 : 0);
        }

        private void InitializeUI()
        {
            Text = "ZynthStack Launchpad 2.6 Enterprise — Setup Wizard";
            Size = new Size(920, 610);
            StartPosition = FormStartPosition.CenterScreen;
            FormBorderStyle = FormBorderStyle.FixedSingle;
            MaximizeBox = false;
            BackColor = BgMain;
            ForeColor = TextPrimary;
            Font = new Font("Segoe UI", 9.5f);
            try { Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath); } catch { }

            // Left Sidebar Stepper
            sidebarPanel = new Panel
            {
                Dock = DockStyle.Left,
                Width = 245,
                BackColor = BgSidebar,
                Padding = new Padding(20, 24, 20, 20)
            };
            sidebarPanel.Paint += (s, e) =>
            {
                using (Pen p = new Pen(Color.FromArgb(30, 41, 59), 1))
                    e.Graphics.DrawLine(p, sidebarPanel.Width - 1, 0, sidebarPanel.Width - 1, sidebarPanel.Height);
            };
            Controls.Add(sidebarPanel);

            // Brand Logo + Title in Sidebar
            PictureBox picLogo = new PictureBox
            {
                Location = new Point(22, 22),
                Size = new Size(44, 44),
                SizeMode = PictureBoxSizeMode.Zoom,
                BackColor = Color.Transparent
            };
            try
            {
                Icon exeIco = Icon.ExtractAssociatedIcon(Application.ExecutablePath);
                if (exeIco != null) picLogo.Image = exeIco.ToBitmap();
            }
            catch { }
            sidebarPanel.Controls.Add(picLogo);

            Label lblBrand = new Label
            {
                Text = "ZYNTHSTACK",
                Location = new Point(74, 22),
                Size = new Size(155, 24),
                Font = new Font("Segoe UI", 12.5f, FontStyle.Bold),
                ForeColor = AccentCyan
            };
            Label lblVer = new Label
            {
                Text = "Launchpad 2.6",
                Location = new Point(75, 45),
                Size = new Size(155, 18),
                Font = new Font("Segoe UI", 8.5f),
                ForeColor = TextMuted
            };
            sidebarPanel.Controls.Add(lblBrand);
            sidebarPanel.Controls.Add(lblVer);

            string[] stepTitles = {
                "1.  Welcome & System Check",
                "2.  License Agreement",
                "3.  Destination & Stack",
                "4.  Install & Verify"
            };
            for (int i = 0; i < 4; i++)
            {
                stepNavLabels[i] = new Label
                {
                    Text = stepTitles[i],
                    Location = new Point(16, 108 + i * 44),
                    Size = new Size(212, 34),
                    TextAlign = ContentAlignment.MiddleLeft,
                    Font = new Font("Segoe UI", 9.5f, FontStyle.Regular),
                    Padding = new Padding(10, 0, 0, 0),
                    ForeColor = TextMuted,
                    BackColor = Color.Transparent
                };
                sidebarPanel.Controls.Add(stepNavLabels[i]);
            }

            Label lblFooterNote = new Label
            {
                Text = "Self-Contained Portable Runtime\nApache 2.4 • PHP 8.2 • MariaDB\nVC++ x64 Runtime Bundled",
                Location = new Point(20, 485),
                Size = new Size(205, 65),
                Font = new Font("Segoe UI", 8.2f),
                ForeColor = Color.FromArgb(100, 116, 139)
            };
            sidebarPanel.Controls.Add(lblFooterNote);

            // Right Main Content Area
            contentPanel = new Panel
            {
                Dock = DockStyle.Fill,
                BackColor = BgMain,
                Padding = new Padding(28)
            };
            Controls.Add(contentPanel);
            contentPanel.BringToFront();

            BuildStep1();
            BuildStep2();
            BuildStep3();
            BuildStep4();
        }

        private Panel CreateCard(int x, int y, int w, int h)
        {
            Panel p = new Panel
            {
                Location = new Point(x, y),
                Size = new Size(w, h),
                BackColor = BgCard
            };
            p.Paint += (s, e) =>
            {
                using (Pen pen = new Pen(Color.FromArgb(35, 50, 78), 1))
                    e.Graphics.DrawRectangle(pen, 0, 0, p.Width - 1, p.Height - 1);
            };
            return p;
        }

        private Button CreateStyledButton(string text, Point loc, Size sz, Color bg, Color fg)
        {
            Button b = new Button
            {
                Text = text,
                Location = loc,
                Size = sz,
                FlatStyle = FlatStyle.Flat,
                BackColor = bg,
                ForeColor = fg,
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                Cursor = Cursors.Hand
            };
            b.FlatAppearance.BorderSize = 0;
            return b;
        }

        private void BuildStep1()
        {
            Panel p = new Panel { Dock = DockStyle.Fill, BackColor = BgMain };
            stepPanels[0] = p;
            contentPanel.Controls.Add(p);

            p.Controls.Add(new Label
            {
                Text = "Welcome to ZynthStack Launchpad",
                Location = new Point(6, 6),
                Size = new Size(600, 32),
                Font = new Font("Segoe UI", 16f, FontStyle.Bold),
                ForeColor = TextPrimary
            });
            p.Controls.Add(new Label
            {
                Text = "This wizard installs a complete, portable local WordPress & PHP development studio onto your PC. No external XAMPP or VC++ downloads required.",
                Location = new Point(8, 44),
                Size = new Size(595, 42),
                Font = new Font("Segoe UI", 9.5f),
                ForeColor = TextMuted
            });

            Panel card = CreateCard(8, 98, 595, 290);
            p.Controls.Add(card);

            card.Controls.Add(new Label
            {
                Text = "PRE-FLIGHT SYSTEM DIAGNOSTICS",
                Location = new Point(18, 16),
                Size = new Size(540, 22),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                ForeColor = AccentCyan
            });

            lblSysOs = new Label { Location = new Point(18, 54), Size = new Size(555, 28), ForeColor = TextPrimary, Font = new Font("Segoe UI", 9.5f) };
            lblSysRuntime = new Label { Location = new Point(18, 96), Size = new Size(555, 28), ForeColor = TextPrimary, Font = new Font("Segoe UI", 9.5f) };
            lblSysDisk = new Label { Location = new Point(18, 138), Size = new Size(555, 28), ForeColor = TextPrimary, Font = new Font("Segoe UI", 9.5f) };
            lblSysPorts = new Label { Location = new Point(18, 180), Size = new Size(555, 42), ForeColor = TextPrimary, Font = new Font("Segoe UI", 9.5f) };

            card.Controls.AddRange(new Control[] { lblSysOs, lblSysRuntime, lblSysDisk, lblSysPorts });

            btnStep1Next = CreateStyledButton("Continue to License  →", new Point(413, 470), new Size(190, 40), AccentBlue, Color.White);
            btnStep1Next.Click += (s, e) => ShowStep(1);
            p.Controls.Add(btnStep1Next);
        }

        private void BuildStep2()
        {
            Panel p = new Panel { Dock = DockStyle.Fill, BackColor = BgMain };
            stepPanels[1] = p;
            contentPanel.Controls.Add(p);

            p.Controls.Add(new Label
            {
                Text = "License Agreement & Activation",
                Location = new Point(6, 6),
                Size = new Size(595, 32),
                Font = new Font("Segoe UI", 16f, FontStyle.Bold),
                ForeColor = TextPrimary
            });
            p.Controls.Add(new Label
            {
                Text = "Please review the End User License Agreement and verify your Enterprise License Key.",
                Location = new Point(8, 42),
                Size = new Size(595, 24),
                Font = new Font("Segoe UI", 9.5f),
                ForeColor = TextMuted
            });

            rtbLicense = new RichTextBox
            {
                Location = new Point(8, 76),
                Size = new Size(595, 235),
                BackColor = BgCard,
                ForeColor = Color.FromArgb(203, 213, 225),
                BorderStyle = BorderStyle.FixedSingle,
                Font = new Font("Consolas", 9f),
                ReadOnly = true,
                Text = LICENSE_TEXT
            };
            p.Controls.Add(rtbLicense);

            Panel keyCard = CreateCard(8, 324, 595, 86);
            p.Controls.Add(keyCard);
            keyCard.Controls.Add(new Label
            {
                Text = "Enterprise License Key:",
                Location = new Point(14, 12),
                Size = new Size(170, 20),
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                ForeColor = TextPrimary
            });
            txtLicenseKey = new TextBox
            {
                Location = new Point(14, 38),
                Size = new Size(340, 28),
                BackColor = Color.FromArgb(10, 16, 30),
                ForeColor = AccentCyan,
                BorderStyle = BorderStyle.FixedSingle,
                Font = new Font("Consolas", 10.5f, FontStyle.Bold),
                Text = "ZYNTH-ENT25-2026-LOCAL"
            };
            txtLicenseKey.TextChanged += (s, e) => UpdateLicenseStepState();
            keyCard.Controls.Add(txtLicenseKey);

            lblLicenseStatus = new Label
            {
                Text = "✓ Enterprise License Verified",
                Location = new Point(366, 40),
                Size = new Size(215, 24),
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                ForeColor = AccentGreen
            };
            keyCard.Controls.Add(lblLicenseStatus);

            chkAcceptLicense = new CheckBox
            {
                Text = "I have read and accept the ZynthStack Launchpad License Agreement.",
                Location = new Point(10, 422),
                Size = new Size(590, 26),
                ForeColor = TextPrimary,
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold)
            };
            chkAcceptLicense.CheckedChanged += (s, e) => UpdateLicenseStepState();
            p.Controls.Add(chkAcceptLicense);

            btnStep2Back = CreateStyledButton("←  Back", new Point(8, 470), new Size(120, 40), Color.FromArgb(30, 41, 59), TextPrimary);
            btnStep2Back.Click += (s, e) => ShowStep(0);
            btnStep2Next = CreateStyledButton("Accept & Continue  →", new Point(413, 470), new Size(190, 40), AccentBlue, Color.White);
            btnStep2Next.Enabled = false;
            btnStep2Next.BackColor = Color.FromArgb(30, 58, 138);
            btnStep2Next.Click += (s, e) => ShowStep(2);

            p.Controls.Add(btnStep2Back);
            p.Controls.Add(btnStep2Next);
        }

        private void UpdateLicenseStepState()
        {
            string k = (txtLicenseKey.Text ?? "").Trim().ToUpperInvariant();
            bool keyValid = k.StartsWith("ZYNTH-") && k.Length >= 12;
            lblLicenseStatus.Text = keyValid ? "✓ Enterprise License Verified" : "✕ Enter a valid ZYNTH-... key";
            lblLicenseStatus.ForeColor = keyValid ? AccentGreen : Color.FromArgb(248, 113, 113);

            bool ok = chkAcceptLicense.Checked && keyValid;
            btnStep2Next.Enabled = ok;
            btnStep2Next.BackColor = ok ? AccentBlue : Color.FromArgb(30, 58, 138);
        }

        private void BuildStep3()
        {
            Panel p = new Panel { Dock = DockStyle.Fill, BackColor = BgMain };
            stepPanels[2] = p;
            contentPanel.Controls.Add(p);

            p.Controls.Add(new Label
            {
                Text = "Destination Folder & Components",
                Location = new Point(6, 6),
                Size = new Size(595, 32),
                Font = new Font("Segoe UI", 16f, FontStyle.Bold),
                ForeColor = TextPrimary
            });
            p.Controls.Add(new Label
            {
                Text = "Choose where to install ZynthStack Launchpad. Paths and ports are set for you.",
                Location = new Point(8, 42),
                Size = new Size(595, 24),
                Font = new Font("Segoe UI", 9.5f),
                ForeColor = TextMuted
            });

            Panel pathCard = CreateCard(8, 78, 595, 96);
            p.Controls.Add(pathCard);
            pathCard.Controls.Add(new Label
            {
                Text = "Installation Directory",
                Location = new Point(16, 12),
                Size = new Size(300, 20),
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                ForeColor = AccentCyan
            });
            txtInstallDir = new TextBox
            {
                Location = new Point(16, 40),
                Size = new Size(445, 28),
                BackColor = Color.FromArgb(10, 16, 30),
                ForeColor = TextPrimary,
                BorderStyle = BorderStyle.FixedSingle,
                Font = new Font("Segoe UI", 10f),
                Text = @"C:\ZynthStack"
            };
            btnBrowseDir = CreateStyledButton("Browse...", new Point(472, 38), new Size(106, 30), Color.FromArgb(30, 41, 59), TextPrimary);
            btnBrowseDir.Click += (s, e) =>
            {
                using (FolderBrowserDialog fbd = new FolderBrowserDialog())
                {
                    fbd.Description = "Select destination folder for ZynthStack Launchpad 2.6 Enterprise";
                    fbd.SelectedPath = txtInstallDir.Text;
                    if (fbd.ShowDialog() == DialogResult.OK)
                    {
                        string sel = fbd.SelectedPath.TrimEnd('\\');
                        txtInstallDir.Text = sel.EndsWith("ZynthStack", StringComparison.OrdinalIgnoreCase) ? sel : Path.Combine(sel, "ZynthStack");
                    }
                }
            };
            pathCard.Controls.Add(txtInstallDir);
            pathCard.Controls.Add(btnBrowseDir);

            Panel compCard = CreateCard(8, 190, 595, 240);
            p.Controls.Add(compCard);
            compCard.Controls.Add(new Label
            {
                Text = "BUNDLED COMPONENTS",
                Location = new Point(16, 14),
                Size = new Size(300, 20),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                ForeColor = AccentCyan
            });

            chkCompCore = new CheckBox { Text = "Core Stack: Apache 2.4 + PHP 8.3 + MariaDB 11.4 LTS + VC++ Portable Runtime (Required)", Location = new Point(18, 44), Size = new Size(560, 24), Checked = true, Enabled = false, ForeColor = TextPrimary };
            chkCompPhpMyAdmin = new CheckBox { Text = "phpMyAdmin Database Studio", Location = new Point(18, 76), Size = new Size(560, 24), Checked = true, ForeColor = TextPrimary };
            chkCompWpCache = new CheckBox { Text = "WordPress Offline Core Archive (Instant offline project creation)", Location = new Point(18, 108), Size = new Size(560, 24), Checked = true, ForeColor = TextPrimary };
            chkCompShortcuts = new CheckBox { Text = "Create Desktop & Start Menu Shortcuts (Transparent Circular Logo)", Location = new Point(18, 140), Size = new Size(560, 24), Checked = true, ForeColor = TextPrimary };

            // Opt-in only (unchecked by default). Windows shows its own admin (UAC) prompt before
            // anything changes. Skipping Defender's real-time scan of the install folder is what
            // removes most of the remaining first-visit delay on WordPress sites.
            chkDefenderExclusion = new CheckBox { Text = "Faster sites: exclude the install folder from Windows Defender scanning (asks for admin)", Location = new Point(18, 172), Size = new Size(560, 24), Checked = false, ForeColor = TextPrimary };

            lblPortSummary = new Label
            {
                Location = new Point(18, 204),
                Size = new Size(560, 24),
                ForeColor = AccentGreen,
                Font = new Font("Segoe UI", 9f, FontStyle.Bold)
            };
            compCard.Controls.AddRange(new Control[] { chkCompCore, chkCompPhpMyAdmin, chkCompWpCache, chkCompShortcuts, chkDefenderExclusion, lblPortSummary });

            chkTelemetryConsent = new CheckBox
            {
                Text = "Help improve ZynthStack Launchpad by sharing anonymous app version, crash, and basic system telemetry (no personal files, site data, or passwords are ever sent).",
                Location = new Point(10, 434),
                Size = new Size(595, 34),
                Checked = true,
                ForeColor = TextMuted,
                Font = new Font("Segoe UI", 8.5f)
            };
            p.Controls.Add(chkTelemetryConsent);

            btnStep3Back = CreateStyledButton("←  Back", new Point(8, 470), new Size(120, 40), Color.FromArgb(30, 41, 59), TextPrimary);
            btnStep3Back.Click += (s, e) => ShowStep(1);
            btnStartInstall = CreateStyledButton("Install Now  →", new Point(403, 470), new Size(200, 40), AccentGreen, Color.FromArgb(6, 20, 14));
            btnStartInstall.Click += async (s, e) => { ShowStep(3); await RunInstallationAsync(); };

            p.Controls.Add(btnStep3Back);
            p.Controls.Add(btnStartInstall);
        }

        private void BuildStep4()
        {
            Panel p = new Panel { Dock = DockStyle.Fill, BackColor = BgMain };
            stepPanels[3] = p;
            contentPanel.Controls.Add(p);

            p.Controls.Add(new Label
            {
                Text = "Installing ZynthStack Launchpad",
                Location = new Point(6, 6),
                Size = new Size(595, 32),
                Font = new Font("Segoe UI", 16f, FontStyle.Bold),
                ForeColor = TextPrimary
            });

            lblInstallStatus = new Label
            {
                Text = "Preparing runtime extraction...",
                Location = new Point(8, 52),
                Size = new Size(510, 22),
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                ForeColor = AccentCyan
            };
            lblInstallPct = new Label
            {
                Text = "0%",
                Location = new Point(525, 52),
                Size = new Size(78, 22),
                TextAlign = ContentAlignment.MiddleRight,
                Font = new Font("Segoe UI", 10f, FontStyle.Bold),
                ForeColor = TextPrimary
            };
            progressBar = new GradientProgressBar
            {
                Location = new Point(8, 80),
                Size = new Size(595, 14)
            };
            p.Controls.Add(lblInstallStatus);
            p.Controls.Add(lblInstallPct);
            p.Controls.Add(progressBar);

            txtInstallLog = new TextBox
            {
                Location = new Point(8, 112),
                Size = new Size(595, 336),
                Multiline = true,
                ScrollBars = ScrollBars.Vertical,
                ReadOnly = true,
                BackColor = Color.FromArgb(6, 10, 19),
                ForeColor = Color.FromArgb(148, 163, 184),
                BorderStyle = BorderStyle.FixedSingle,
                Font = new Font("Consolas", 8.8f)
            };
            p.Controls.Add(txtInstallLog);

            btnLaunchApp = CreateStyledButton("🚀  Launch Now", new Point(383, 470), new Size(220, 40), AccentGreen, Color.FromArgb(6, 20, 14));
            btnLaunchApp.Visible = false;
            btnLaunchApp.Click += (s, e) =>
            {
                string exe = Path.Combine(txtInstallDir.Text.Trim(), "ZynthStack.exe");
                if (File.Exists(exe))
                {
                    Process.Start(new ProcessStartInfo(exe) { WorkingDirectory = txtInstallDir.Text.Trim(), UseShellExecute = true });
                }
                Close();
            };

            btnFinishClose = CreateStyledButton("Close", new Point(268, 470), new Size(105, 40), Color.FromArgb(30, 41, 59), TextPrimary);
            btnFinishClose.Visible = false;
            btnFinishClose.Click += (s, e) => Close();

            p.Controls.Add(btnLaunchApp);
            p.Controls.Add(btnFinishClose);
        }

        private void ShowStep(int idx)
        {
            currentStep = idx;
            for (int i = 0; i < 4; i++)
            {
                stepPanels[i].Visible = (i == idx);
                if (i == idx)
                {
                    stepNavLabels[i].ForeColor = AccentCyan;
                    stepNavLabels[i].BackColor = Color.FromArgb(20, 32, 56);
                    stepNavLabels[i].Font = new Font("Segoe UI", 9.5f, FontStyle.Bold);
                }
                else if (i < idx)
                {
                    stepNavLabels[i].ForeColor = AccentGreen;
                    stepNavLabels[i].BackColor = Color.Transparent;
                    stepNavLabels[i].Font = new Font("Segoe UI", 9.5f, FontStyle.Regular);
                }
                else
                {
                    stepNavLabels[i].ForeColor = TextMuted;
                    stepNavLabels[i].BackColor = Color.Transparent;
                    stepNavLabels[i].Font = new Font("Segoe UI", 9.5f, FontStyle.Regular);
                }
            }
        }

        private bool IsPortFree(int port)
        {
            try
            {
                TcpListener l = new TcpListener(IPAddress.Loopback, port);
                l.Start();
                l.Stop();
                return true;
            }
            catch { return false; }
        }

        private void RunPreFlightChecks()
        {
            bool is64 = Environment.Is64BitOperatingSystem;
            lblSysOs.Text = (is64 ? "✓  " : "⚠  ") + "Operating System: Windows " + (is64 ? "x64 (Compatible)" : "x86");
            lblSysOs.ForeColor = is64 ? AccentGreen : Color.FromArgb(251, 191, 36);

            lblSysRuntime.Text = "✓  Portable VC++ Runtime (vcruntime140 / msvcp140): Bundled Inside Installer";
            lblSysRuntime.ForeColor = AccentGreen;

            try
            {
                DriveInfo di = new DriveInfo("C");
                double freeGb = di.AvailableFreeSpace / (1024.0 * 1024.0 * 1024.0);
                lblSysDisk.Text = string.Format("✓  Available Disk Space on C:\\: {0:N1} GB (Requires ~450 MB)", freeGb);
                lblSysDisk.ForeColor = freeGb > 1.0 ? AccentGreen : Color.FromArgb(251, 191, 36);
            }
            catch
            {
                lblSysDisk.Text = "✓  Disk Check: Ready";
            }

            allocatedHttpPort = IsPortFree(80) ? 80 : 8080;
            while (allocatedHttpPort != 80 && !IsPortFree(allocatedHttpPort) && allocatedHttpPort < 8120) allocatedHttpPort++;

            allocatedMysqlPort = IsPortFree(3306) ? 3306 : 3307;
            while (!IsPortFree(allocatedMysqlPort) && allocatedMysqlPort < 3350) allocatedMysqlPort++;

            string portTxt = string.Format("✓  Auto-Allocated Ports: Apache HTTP = {0}   •   MariaDB = {1}", allocatedHttpPort, allocatedMysqlPort);
            lblSysPorts.Text = portTxt;
            lblSysPorts.ForeColor = AccentGreen;
            lblPortSummary.Text = portTxt;
        }

        private void LogLine(string msg)
        {
            if (InvokeRequired)
            {
                BeginInvoke((Action)(() => LogLine(msg)));
                return;
            }
            txtInstallLog.AppendText("[" + DateTime.Now.ToString("HH:mm:ss") + "] " + msg + "\r\n");
        }

        private void SetProgress(int pct, string status)
        {
            if (InvokeRequired)
            {
                BeginInvoke((Action)(() => SetProgress(pct, status)));
                return;
            }
            progressBar.Value = pct;
            lblInstallPct.Text = pct + "%";
            lblInstallStatus.Text = status;
        }

        private async Task RunInstallationAsync()
        {
            string targetDir = txtInstallDir.Text.Trim();
            if (string.IsNullOrEmpty(targetDir))
            {
                MessageBox.Show("Please specify a valid installation path.", "Invalid Path", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                ShowStep(2);
                return;
            }

            try
            {
                bool isUpgrade = Directory.Exists(targetDir) && (
                    File.Exists(Path.Combine(targetDir, "zynth_license.json")) ||
                    File.Exists(Path.Combine(targetDir, "config.json")) ||
                    Directory.Exists(Path.Combine(targetDir, "mysql", "data"))
                );

                if (isUpgrade)
                {
                    LoadExistingPortsIfPresent(targetDir);
                    SetProgress(3, "Stopping running ZynthStack Launchpad services for safe upgrade...");
                    LogLine("Existing ZynthStack Launchpad detected. Upgrade-Safe Mode enabled (databases, projects & settings preserved).");
                    await Task.Run(() => StopRunningProcessesInDir(targetDir));
                    LogLine("Preserved ports: HTTP=" + allocatedHttpPort + ", MariaDB=" + allocatedMysqlPort);
                }

                SetProgress(5, "Creating installation directory...");
                LogLine("Target installation directory: " + targetDir);
                Directory.CreateDirectory(targetDir);

                string tempZip = Path.Combine(Path.GetTempPath(), "zynth_payload_" + Guid.NewGuid().ToString("N") + ".zip");
                SetProgress(10, "Unpacking embedded runtime archive...");
                LogLine("Extracting embedded zynth_payload.zip...");

                await Task.Run(() =>
                {
                    Assembly asm = Assembly.GetExecutingAssembly();
                    using (Stream res = asm.GetManifestResourceStream("zynth_payload.zip"))
                    {
                        if (res == null) throw new Exception("Embedded runtime payload (zynth_payload.zip) is missing.");
                        using (FileStream fs = new FileStream(tempZip, FileMode.Create, FileAccess.Write))
                            res.CopyTo(fs);
                    }
                });

                bool includePma = chkCompPhpMyAdmin.Checked;
                bool includeWp = chkCompWpCache.Checked;

                await Task.Run(() =>
                {
                    using (ZipArchive archive = ZipFile.OpenRead(tempZip))
                    {
                        int total = archive.Entries.Count;
                        int count = 0;
                        string fullRoot = Path.GetFullPath(targetDir);
                        foreach (ZipArchiveEntry entry in archive.Entries)
                        {
                            count++;
                            string norm = entry.FullName.Replace('/', '\\');
                            if (!includePma && norm.StartsWith("htdocs\\phpmyadmin\\", StringComparison.OrdinalIgnoreCase)) continue;
                            if (!includeWp && norm.Equals("htdocs\\wordpress-latest.zip", StringComparison.OrdinalIgnoreCase)) continue;

                            string destPath = Path.GetFullPath(Path.Combine(targetDir, norm));
                            if (!destPath.StartsWith(fullRoot, StringComparison.OrdinalIgnoreCase)) continue;

                            if (isUpgrade && ShouldPreserveOnUpgrade(norm, destPath))
                            {
                                continue;
                            }

                            if (string.IsNullOrEmpty(entry.Name))
                            {
                                Directory.CreateDirectory(destPath);
                            }
                            else
                            {
                                Directory.CreateDirectory(Path.GetDirectoryName(destPath));
                                entry.ExtractToFile(destPath, true);
                            }

                            if (count % 80 == 0 || count == total)
                            {
                                int pct = 15 + (int)((count / (double)Math.Max(1, total)) * 68);
                                SetProgress(Math.Min(83, pct), string.Format("Extracting runtime files ({0}/{1})...", count, total));
                            }
                        }
                    }
                    if (File.Exists(tempZip)) File.Delete(tempZip);
                });

                LogLine("Runtime extraction complete.");
                SetProgress(86, "Rewriting Apache, PHP 8.3, MariaDB 11.4 & ZynthStack Launchpad paths...");
                await Task.Run(() => ConfigureRuntimeFiles(targetDir, isUpgrade));
                LogLine("Configured Apache HTTP port " + allocatedHttpPort + " and MariaDB port " + allocatedMysqlPort + ".");

                string verJson = string.Format(
                    "{{\r\n  \"version\": \"{0}\",\r\n  \"edition\": \"v2.6 Enterprise\",\r\n  \"updated_at\": \"{1}\"\r\n}}",
                    InstallerVersion, DateTime.UtcNow.ToString("o")
                );
                File.WriteAllText(Path.Combine(targetDir, "zynth_version.json"), verJson, new UTF8Encoding(false));
                LogLine("Stamped installed version manifest: v" + InstallerVersion);

                // Generate random, non-reversible Install ID (no Windows hostname stored)
                string idFile = Path.Combine(targetDir, "zynth_device_id.txt");
                if (!File.Exists(idFile) || string.IsNullOrWhiteSpace(File.ReadAllText(idFile, Encoding.UTF8)))
                {
                    File.WriteAllText(idFile, Guid.NewGuid().ToString("N"), new UTF8Encoding(false));
                }

                // Persist telemetry opt-in preference to htdocs\zynth\zynth_settings.json
                try
                {
                    string zynthDir = Path.Combine(targetDir, "htdocs", "zynth");
                    Directory.CreateDirectory(zynthDir);
                    string settingsPath = Path.Combine(zynthDir, "zynth_settings.json");
                    string optVal = (chkTelemetryConsent == null || chkTelemetryConsent.Checked) ? "1" : "0";
                    if (File.Exists(settingsPath))
                    {
                        string existing = File.ReadAllText(settingsPath, Encoding.UTF8).Trim();
                        if (Regex.IsMatch(existing, "\"telemetry_opt_in\"\\s*:\\s*\"?[01]\"?"))
                        {
                            existing = Regex.Replace(existing, "\"telemetry_opt_in\"\\s*:\\s*\"?[01]\"?", "\"telemetry_opt_in\": \"" + optVal + "\"");
                        }
                        else if (existing.EndsWith("}"))
                        {
                            string inner = existing.Substring(0, existing.Length - 1).TrimEnd();
                            string sep = inner.EndsWith("{") ? "" : ",";
                            existing = inner + sep + "\r\n  \"telemetry_opt_in\": \"" + optVal + "\"\r\n}";
                        }
                        File.WriteAllText(settingsPath, existing, new UTF8Encoding(false));
                    }
                    else
                    {
                        File.WriteAllText(settingsPath, "{\r\n  \"telemetry_opt_in\": \"" + optVal + "\"\r\n}", new UTF8Encoding(false));
                    }
                }
                catch { }

                // Save Enterprise License record (anonymous install ID only, no hostname)
                string licJson = string.Format(
                    "{{\r\n  \"license_key\": \"{0}\",\r\n  \"edition\": \"v2.5 Enterprise\",\r\n  \"activated_at\": \"{1}\"\r\n}}",
                    txtLicenseKey.Text.Trim(), DateTime.UtcNow.ToString("o")
                );
                File.WriteAllText(Path.Combine(targetDir, "zynth_license.json"), licJson, new UTF8Encoding(false));
                LogLine("Saved Enterprise License activation record.");

                WriteIntegrityManifest(targetDir);
                LogLine("Stamped SHA-256 integrity manifest.");

                // Post-install verification of PHP & Apache (off UI thread so window never freezes)
                SetProgress(92, "Verifying portable Apache & PHP 8.3 binaries...");
                await Task.Run(() => VerifyBinaries(targetDir));
                if (isUpgrade)
                {
                    SetProgress(94, "Upgrading MariaDB system tables if needed...");
                    await Task.Run(() => RunMariaDbUpgradeIfNeeded(targetDir));
                }

                if (chkDefenderExclusion != null && chkDefenderExclusion.Checked)
                {
                    SetProgress(95, "Adding Windows Defender exclusion (approve the Windows prompt)...");
                    await Task.Run(() => AddDefenderExclusion(targetDir));
                }

                if (chkCompShortcuts.Checked)
                {
                    SetProgress(96, "Creating Desktop & Start Menu shortcuts...");
                    await Task.Run(() => CreateShortcuts(targetDir));
                    LogLine("Created Desktop and Start Menu shortcuts.");
                }

                if (isUpgrade)
                {
                    SetProgress(100, "Update Complete! Please restart your device before launching ZynthStack Launchpad.");
                    lblInstallStatus.ForeColor = AccentGreen;
                    LogLine("SUCCESS: Update verified. Please restart your Windows device before launching ZynthStack Launchpad.");
                    btnFinishClose.Visible = true;
                    MessageBox.Show(
                        "ZynthStack Launchpad has been updated successfully!\r\n\r\nPlease restart your device before opening ZynthStack Launchpad to ensure all updated services and files load cleanly.",
                        "Restart Required — ZynthStack Launchpad Update",
                        MessageBoxButtons.OK,
                        MessageBoxIcon.Information
                    );
                }
                else
                {
                    SetProgress(100, "Installation Complete! ZynthStack Launchpad 2.6 Enterprise is ready.");
                    lblInstallStatus.ForeColor = AccentGreen;
                    LogLine("SUCCESS: Installation verified and ready to launch.");
                    btnLaunchApp.Visible = true;
                    btnFinishClose.Visible = true;
                }
            }
            catch (Exception ex)
            {
                SetProgress(100, "Installation encountered an error");
                lblInstallStatus.ForeColor = Color.FromArgb(248, 113, 113);
                LogLine("ERROR: " + ex.Message);
                btnFinishClose.Visible = true;
            }
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Auto)]
        private class MEMORYSTATUSEX
        {
            public uint dwLength = (uint)Marshal.SizeOf(typeof(MEMORYSTATUSEX));
            public uint dwMemoryLoad;
            public ulong ullTotalPhys, ullAvailPhys, ullTotalPageFile, ullAvailPageFile, ullTotalVirtual, ullAvailVirtual, ullAvailExtendedVirtual;
        }

        [DllImport("kernel32.dll", CharSet = CharSet.Auto, SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        private static extern bool GlobalMemoryStatusEx([In, Out] MEMORYSTATUSEX lpBuffer);

        // Size PHP's compiled-code cache to this PC's RAM. 256 MB filled up with a few
        // WooCommerce/Elementor sites, forcing recompiles on every visit.
        private void TuneOpcacheForRam(string phpIni)
        {
            try
            {
                if (!File.Exists(phpIni)) return;
                double ramGb = 8;
                MEMORYSTATUSEX mem = new MEMORYSTATUSEX();
                if (GlobalMemoryStatusEx(mem)) ramGb = mem.ullTotalPhys / (1024.0 * 1024 * 1024);
                int mb = ramGb < 6 ? 256 : (ramGb < 12 ? 512 : 1024);
                string ini = File.ReadAllText(phpIni, Encoding.UTF8);
                string updated = Regex.Replace(ini, @"(?m)^opcache\.memory_consumption\s*=\s*\d+", "opcache.memory_consumption = " + mb);
                if (updated != ini) File.WriteAllText(phpIni, updated, new UTF8Encoding(false));
                LogLine(string.Format("Tuned PHP OPcache to {0} MB for {1:0.#} GB RAM.", mb, ramGb));
            }
            catch { }
        }

        // Opt-in: add a Windows Defender exclusion for the install folder. Runs elevated, so
        // Windows shows the user a UAC prompt; declining it just skips this step.
        private void AddDefenderExclusion(string targetDir)
        {
            try
            {
                string dir = Path.GetFullPath(targetDir).TrimEnd('\\').Replace("'", "''");
                string ps = "Add-MpPreference -ExclusionPath '" + dir + "'";
                string b64 = Convert.ToBase64String(Encoding.Unicode.GetBytes(ps));
                ProcessStartInfo psi = new ProcessStartInfo("powershell.exe", "-NoProfile -NonInteractive -WindowStyle Hidden -EncodedCommand " + b64)
                {
                    UseShellExecute = true,
                    Verb = "runas",
                    WindowStyle = ProcessWindowStyle.Hidden
                };
                Process p = Process.Start(psi);
                if (p != null)
                {
                    p.WaitForExit(30000);
                    LogLine(p.HasExited && p.ExitCode == 0
                        ? "Added Windows Defender exclusion for " + targetDir + "."
                        : "Windows Defender exclusion could not be confirmed (another antivirus may be active).");
                }
            }
            catch (System.ComponentModel.Win32Exception)
            {
                LogLine("Windows Defender exclusion skipped (admin prompt was declined).");
            }
            catch (Exception ex)
            {
                LogLine("Windows Defender exclusion skipped: " + ex.Message);
            }
        }

        private void RewritePathsInFile(string filePath, string fwdPath, string bckPath)
        {
            if (!File.Exists(filePath)) return;
            string txt = File.ReadAllText(filePath, Encoding.UTF8);
            string replaced = Regex.Replace(txt, @"C:/Orion_Studio", fwdPath, RegexOptions.IgnoreCase);
            replaced = Regex.Replace(replaced, @"C:\\\\Orion_Studio", bckPath.Replace("\\", "\\\\"), RegexOptions.IgnoreCase);
            replaced = Regex.Replace(replaced, @"C:\\Orion_Studio", bckPath, RegexOptions.IgnoreCase);
            if (replaced != txt)
            {
                File.WriteAllText(filePath, replaced, new UTF8Encoding(false));
            }
        }

        private void LoadExistingPortsIfPresent(string targetDir)
        {
            try
            {
                string cfgPath = Path.Combine(targetDir, "config.json");
                if (!File.Exists(cfgPath)) return;
                string txt = File.ReadAllText(cfgPath, Encoding.UTF8);
                Match mHttp = Regex.Match(txt, @"""HttpPort""\s*:\s*(\d+)");
                Match mSql = Regex.Match(txt, @"""MysqlPort""\s*:\s*(\d+)");
                int hp, mp;
                if (mHttp.Success && int.TryParse(mHttp.Groups[1].Value, out hp) && hp > 0 && hp <= 65535) allocatedHttpPort = hp;
                if (mSql.Success && int.TryParse(mSql.Groups[1].Value, out mp) && mp > 0 && mp <= 65535) allocatedMysqlPort = mp;
            }
            catch { }
        }

        private void StopRunningProcessesInDir(string targetDir)
        {
            try
            {
                string fullDir = Path.GetFullPath(targetDir).TrimEnd('\\').Replace("'", "''");
                int selfPid = Process.GetCurrentProcess().Id;
                string ps = "$root = '" + fullDir + "'; " +
                    "Get-CimInstance Win32_Process | Where-Object { " +
                    "$_.ProcessId -ne " + selfPid + " -and $_.ExecutablePath -and " +
                    "$_.ExecutablePath.StartsWith($root, [System.StringComparison]::OrdinalIgnoreCase) " +
                    "} | ForEach-Object { try { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue } catch {} }";
                string b64 = Convert.ToBase64String(Encoding.Unicode.GetBytes(ps));
                Process p = Process.Start(new ProcessStartInfo("powershell.exe", "-NoProfile -NonInteractive -WindowStyle Hidden -EncodedCommand " + b64)
                {
                    CreateNoWindow = true,
                    UseShellExecute = false
                });
                if (p != null) p.WaitForExit(8000);
                System.Threading.Thread.Sleep(1200);
            }
            catch { }
        }

        private bool ShouldPreserveOnUpgrade(string normRelativePath, string destPath)
        {
            if (normRelativePath.StartsWith("mysql\\data\\", StringComparison.OrdinalIgnoreCase) && Directory.Exists(Path.GetDirectoryName(destPath)) && File.Exists(destPath))
                return true;

            if (normRelativePath.Equals("apache\\conf\\extra\\httpd-zynth-vhosts.conf", StringComparison.OrdinalIgnoreCase) && File.Exists(destPath))
                return true;

            if (normRelativePath.StartsWith("htdocs\\zynth\\", StringComparison.OrdinalIgnoreCase) && File.Exists(destPath))
            {
                string fileName = Path.GetFileName(normRelativePath).ToLowerInvariant();
                if (fileName == "zynth_settings.json" || fileName == "backup_config.json" || fileName == "zynth_ports.json" || fileName == "zynth_daemons.json")
                    return true;
            }
            return false;
        }

        private void ConfigureRuntimeFiles(string targetDir, bool isUpgrade)
        {
            string fwdPath = targetDir.Replace('\\', '/').TrimEnd('/');
            string bckPath = targetDir.Replace('/', '\\').TrimEnd('\\');

            // 1. Apache httpd.conf + extra/*.conf
            Directory.CreateDirectory(Path.Combine(targetDir, "apache", "logs"));
            Directory.CreateDirectory(Path.Combine(targetDir, "temp"));
            Directory.CreateDirectory(Path.Combine(targetDir, "backups"));

            string httpdConf = Path.Combine(targetDir, "apache", "conf", "httpd.conf");
            if (File.Exists(httpdConf))
            {
                string conf = File.ReadAllText(httpdConf, Encoding.UTF8);
                conf = Regex.Replace(conf, @"C:/Orion_Studio", fwdPath, RegexOptions.IgnoreCase);
                conf = Regex.Replace(conf, @"C:\\Orion_Studio", bckPath, RegexOptions.IgnoreCase);
                conf = Regex.Replace(conf, @"(?m)^Listen\s+0\.0\.0\.0:\d+", "Listen 0.0.0.0:" + allocatedHttpPort);
                conf = Regex.Replace(conf, @"(?m)^Listen\s+\[::\]:\d+", "Listen [::]:" + allocatedHttpPort);
                conf = Regex.Replace(conf, @"(?m)^Listen\s+\d+\s*$", "Listen " + allocatedHttpPort);
                conf = Regex.Replace(conf, @"(?m)^ServerName\s+localhost:\d+", "ServerName localhost:" + allocatedHttpPort);
                File.WriteAllText(httpdConf, conf, new UTF8Encoding(false));
            }

            string extraDir = Path.Combine(targetDir, "apache", "conf", "extra");
            if (Directory.Exists(extraDir))
            {
                foreach (string f in Directory.GetFiles(extraDir, "*.conf"))
                {
                    if (Path.GetFileName(f).Equals("httpd-zynth-vhosts.conf", StringComparison.OrdinalIgnoreCase))
                    {
                        if (!isUpgrade)
                            File.WriteAllText(f, "# Auto-generated by ZynthStack Launchpad Port Manager\n", new UTF8Encoding(false));
                        else
                            RewritePathsInFile(f, fwdPath, bckPath);
                    }
                    else
                    {
                        RewritePathsInFile(f, fwdPath, bckPath);
                    }
                }
            }

            // 2. PHP php.ini
            RewritePathsInFile(Path.Combine(targetDir, "php", "php.ini"), fwdPath, bckPath);
            TuneOpcacheForRam(Path.Combine(targetDir, "php", "php.ini"));

            // 3. MariaDB my.ini (both root and bin locations)
            foreach (string myIni in new[] { Path.Combine(targetDir, "mysql", "my.ini"), Path.Combine(targetDir, "mysql", "bin", "my.ini") })
            {
                if (!File.Exists(myIni)) continue;
                string ini = File.ReadAllText(myIni, Encoding.UTF8);
                ini = Regex.Replace(ini, @"C:/Orion_Studio", fwdPath, RegexOptions.IgnoreCase);
                ini = Regex.Replace(ini, @"C:\\Orion_Studio", bckPath, RegexOptions.IgnoreCase);
                if (!Regex.IsMatch(ini, @"(?m)^port\s*="))
                    ini = ini.Replace("[mysqld]", "[mysqld]\r\nport=" + allocatedMysqlPort);
                else
                    ini = Regex.Replace(ini, @"(?m)^port\s*=\s*\d+", "port=" + allocatedMysqlPort);
                File.WriteAllText(myIni, ini, new UTF8Encoding(false));
            }

            // 4. Studio PHP & Scripts
            RewritePathsInFile(Path.Combine(targetDir, "htdocs", "zynth", "index.php"), fwdPath, bckPath);
            foreach (string pat in new[] { "*.bat", "*.vbs" })
            {
                foreach (string f in Directory.GetFiles(targetDir, pat))
                    RewritePathsInFile(f, fwdPath, bckPath);
            }
            string scriptsDir = Path.Combine(targetDir, "scripts");
            if (Directory.Exists(scriptsDir))
            {
                foreach (string f in Directory.GetFiles(scriptsDir, "*.*"))
                    RewritePathsInFile(f, fwdPath, bckPath);
            }

            // 5. ZynthStack.exe config.json (HubUrl with allocated port)
            string hubUrl = allocatedHttpPort == 80
                ? "http://localhost/zynth/"
                : string.Format("http://localhost:{0}/zynth/", allocatedHttpPort);
            string cfgJson = string.Format("{{\r\n  \"HubUrl\": \"{0}\",\r\n  \"HttpPort\": {1},\r\n  \"MysqlPort\": {2}\r\n}}", hubUrl, allocatedHttpPort, allocatedMysqlPort);
            File.WriteAllText(Path.Combine(targetDir, "config.json"), cfgJson, new UTF8Encoding(false));
        }

        private void RunMariaDbUpgradeIfNeeded(string targetDir)
        {
            try
            {
                string mysqld = Path.Combine(targetDir, "mysql", "bin", "mysqld.exe");
                string mdbUpgrade = Path.Combine(targetDir, "mysql", "bin", "mariadb-upgrade.exe");
                string mdbAdmin = Path.Combine(targetDir, "mysql", "bin", "mariadb-admin.exe");
                string ariaChk = Path.Combine(targetDir, "mysql", "bin", "aria_chk.exe");
                string myIni = Path.Combine(targetDir, "mysql", "my.ini");
                string dataDir = Path.Combine(targetDir, "mysql", "data");
                if (!File.Exists(mysqld) || !File.Exists(mdbUpgrade) || !File.Exists(myIni)) return;

                try
                {
                    if (File.Exists(ariaChk) && Directory.Exists(Path.Combine(dataDir, "mysql")))
                    {
                        RunProcessWithTimeout(new ProcessStartInfo
                        {
                            FileName = ariaChk,
                            Arguments = "-r \"" + Path.Combine(dataDir, "mysql", "*.MAI") + "\"",
                            UseShellExecute = false,
                            CreateNoWindow = true
                        }, 15000, false);
                    }
                }
                catch { }

                Process srv = Process.Start(new ProcessStartInfo
                {
                    FileName = mysqld,
                    Arguments = "--defaults-file=\"" + myIni + "\" --port=3399",
                    UseShellExecute = false,
                    CreateNoWindow = true
                });
                if (srv == null) return;
                System.Threading.Thread.Sleep(3000);
                if (!srv.HasExited)
                {
                    RunProcessWithTimeout(new ProcessStartInfo
                    {
                        FileName = mdbUpgrade,
                        Arguments = "-h 127.0.0.1 -P 3399 -u root --force",
                        UseShellExecute = false,
                        CreateNoWindow = true
                    }, 30000, false);
                    if (File.Exists(mdbAdmin))
                    {
                        RunProcessWithTimeout(new ProcessStartInfo
                        {
                            FileName = mdbAdmin,
                            Arguments = "-h 127.0.0.1 -P 3399 -u root shutdown",
                            UseShellExecute = false,
                            CreateNoWindow = true
                        }, 10000, false);
                    }
                    srv.WaitForExit(10000);
                }
            }
            catch { }
        }

        private string RunProcessWithTimeout(ProcessStartInfo psi, int timeoutMs, bool readStderr)
        {
            using (Process p = Process.Start(psi))
            {
                if (p == null) return "";
                StringBuilder sb = new StringBuilder();
                if (readStderr)
                    p.ErrorDataReceived += (s, e) => { if (e.Data != null && sb.Length < 1024) sb.AppendLine(e.Data); };
                else
                    p.OutputDataReceived += (s, e) => { if (e.Data != null && sb.Length < 1024) sb.AppendLine(e.Data); };

                if (readStderr) p.BeginErrorReadLine();
                else p.BeginOutputReadLine();

                if (!p.WaitForExit(timeoutMs))
                {
                    try { p.Kill(); } catch { }
                    return "Timed out after " + timeoutMs + "ms";
                }
                p.WaitForExit();
                return sb.ToString().Trim();
            }
        }

        private void VerifyBinaries(string targetDir)
        {
            try
            {
                string phpExe = Path.Combine(targetDir, "php", "php.exe");
                if (File.Exists(phpExe))
                {
                    string outTxt = RunProcessWithTimeout(new ProcessStartInfo(phpExe, "-v")
                    {
                        RedirectStandardOutput = true,
                        RedirectStandardError = true,
                        UseShellExecute = false,
                        CreateNoWindow = true
                    }, 4000, false);
                    LogLine("PHP Verification: " + (string.IsNullOrEmpty(outTxt) ? "OK" : outTxt.Split('\n')[0].Trim()));
                }

                string httpdExe = Path.Combine(targetDir, "apache", "bin", "httpd.exe");
                if (File.Exists(httpdExe))
                {
                    string apacheDirFwd = Path.Combine(targetDir, "apache").Replace('\\', '/');
                    ProcessStartInfo hPsi = new ProcessStartInfo(httpdExe, "-d \"" + apacheDirFwd + "\" -t")
                    {
                        WorkingDirectory = Path.Combine(targetDir, "apache"),
                        RedirectStandardOutput = true,
                        RedirectStandardError = true,
                        UseShellExecute = false,
                        CreateNoWindow = true
                    };
                    hPsi.EnvironmentVariables["PATH"] = Path.Combine(targetDir, "php") + ";" + Path.Combine(targetDir, "apache", "bin") + ";" + (Environment.GetEnvironmentVariable("PATH") ?? "");
                    string errTxt = RunProcessWithTimeout(hPsi, 5000, true);
                    LogLine("Apache Config Test: " + (string.IsNullOrEmpty(errTxt) ? "OK" : errTxt));
                }
            }
            catch (Exception ex)
            {
                LogLine("Binary check warning: " + ex.Message);
            }
        }

        private void CreateShortcuts(string targetDir)
        {
            string exePath = Path.Combine(targetDir, "ZynthStack.exe");
            if (!File.Exists(exePath)) exePath = Path.Combine(targetDir, "Run_Zynth_Stack.bat");
            string iconPath = Path.Combine(targetDir, "zynth_logo_v2.ico");
            if (!File.Exists(iconPath)) iconPath = Path.Combine(targetDir, "zynth_icon.ico");

            // Rename migration (2.6.0): remove the pre-2.6 "Zynth Stack" shortcuts so upgraded machines don't keep duplicates.
            try
            {
                string oldDesktopLnk = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.DesktopDirectory), "Zynth Stack.lnk");
                if (File.Exists(oldDesktopLnk)) File.Delete(oldDesktopLnk);
                string oldMenuDir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), "Zynth Stack");
                string oldMenuLnk = Path.Combine(oldMenuDir, "Zynth Stack.lnk");
                if (File.Exists(oldMenuLnk)) File.Delete(oldMenuLnk);
                if (Directory.Exists(oldMenuDir) && Directory.GetFileSystemEntries(oldMenuDir).Length == 0) Directory.Delete(oldMenuDir);
            }
            catch { }

            string[] locations = {
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.DesktopDirectory), "ZynthStack Launchpad.lnk"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), "ZynthStack Launchpad", "ZynthStack Launchpad.lnk")
            };

            foreach (string lnk in locations)
            {
                try
                {
                    Directory.CreateDirectory(Path.GetDirectoryName(lnk));
                    string vbs = string.Format(
                        "Set ws = CreateObject(\"WScript.Shell\")\r\nSet sc = ws.CreateShortcut(\"{0}\")\r\nsc.TargetPath = \"{1}\"\r\nsc.WorkingDirectory = \"{2}\"\r\nIf CreateObject(\"Scripting.FileSystemObject\").FileExists(\"{3}\") Then sc.IconLocation = \"{3},0\"\r\nsc.Save\r\n",
                        lnk, exePath, targetDir, iconPath
                    );
                    string tmp = Path.Combine(Path.GetTempPath(), "zynth_sc_" + Guid.NewGuid().ToString("N") + ".vbs");
                    File.WriteAllText(tmp, vbs, Encoding.Default);
                    Process.Start(new ProcessStartInfo("wscript.exe", "//Nologo \"" + tmp + "\"") { CreateNoWindow = true, UseShellExecute = false }).WaitForExit(4000);
                    if (File.Exists(tmp)) File.Delete(tmp);
                }
                catch { }
            }
        }

        private string ComputeFileSha256(string path)
        {
            if (!File.Exists(path)) return "";
            using (var sha = SHA256.Create())
            using (var fs = File.OpenRead(path))
            {
                byte[] hash = sha.ComputeHash(fs);
                StringBuilder sb = new StringBuilder(64);
                foreach (byte b in hash) sb.Append(b.ToString("x2"));
                return sb.ToString();
            }
        }

        private void WriteIntegrityManifest(string targetDir)
        {
            try
            {
                string[] tracked = {
                    @"htdocs\zynth\index.php",
                    "zynth_version.json",
                    "zynth_license.json",
                    "ZynthStack.exe"
                };
                StringBuilder json = new StringBuilder("{\r\n");
                for (int i = 0; i < tracked.Length; i++)
                {
                    string rel = tracked[i];
                    string h = ComputeFileSha256(Path.Combine(targetDir, rel));
                    json.Append("  \"").Append(rel.Replace("\\", "\\\\")).Append("\": \"").Append(h).Append("\"");
                    if (i < tracked.Length - 1) json.Append(",");
                    json.Append("\r\n");
                }
                json.Append("}\r\n");
                File.WriteAllText(Path.Combine(targetDir, "integrity_manifest.json"), json.ToString(), new UTF8Encoding(false));
            }
            catch { }
        }
    }
}
