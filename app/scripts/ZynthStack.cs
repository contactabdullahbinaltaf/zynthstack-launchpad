using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Net;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using System.Windows.Forms;
using Microsoft.Win32;

[assembly: AssemblyTitle("ZynthStack Launchpad")]
[assembly: AssemblyDescription("Local server for WordPress and PHP. One click to a running site.")]
[assembly: AssemblyCompany("ZynthStack")]
[assembly: AssemblyProduct("ZynthStack Launchpad")]
[assembly: AssemblyCopyright("Copyright © 2026 ZynthStack")]
[assembly: AssemblyVersion("2.7.1.0")]
[assembly: AssemblyFileVersion("2.7.1.0")]

namespace ZynthStack
{
    public class Program
    {
        [DllImport("user32.dll")]
        public static extern bool SetProcessDPIAware();

        [DllImport("user32.dll")]
        public static extern bool EnumWindows(EnumWindowsProc lpEnumFunc, IntPtr lParam);
        public delegate bool EnumWindowsProc(IntPtr hWnd, IntPtr lParam);

        [DllImport("user32.dll")]
        public static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint lpdwProcessId);

        [DllImport("user32.dll", CharSet = CharSet.Auto)]
        public static extern int GetWindowText(IntPtr hWnd, StringBuilder lpString, int nMaxCount);

        [DllImport("user32.dll", SetLastError = true, CharSet = CharSet.Auto)]
        public static extern int GetClassName(IntPtr hWnd, StringBuilder lpClassName, int nMaxCount);

        [DllImport("user32.dll")]
        public static extern bool IsWindowVisible(IntPtr hWnd);

        [DllImport("user32.dll")]
        public static extern bool IsWindow(IntPtr hWnd);

        [DllImport("user32.dll")]
        public static extern bool IsZoomed(IntPtr hWnd);

        [DllImport("user32.dll")]
        public static extern bool ShowWindow(IntPtr hWnd, int nCmdShow);

        [DllImport("user32.dll")]
        public static extern bool SetForegroundWindow(IntPtr hWnd);

        [DllImport("user32.dll", CharSet = CharSet.Auto)]
        public static extern IntPtr SendMessage(IntPtr hWnd, uint Msg, IntPtr wParam, IntPtr lParam);

        [DllImport("user32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        public static extern IntPtr LoadImage(IntPtr hInst, string lpszName, uint uType, int cxDesired, int cyDesired, uint fuLoad);

        [DllImport("user32.dll")]
        public static extern int GetSystemMetrics(int nIndex);

        public const uint WM_SETICON = 0x0080;
        public const uint IMAGE_ICON = 1;
        public const uint LR_LOADFROMFILE = 0x00000010;
        public const int SM_CXICON = 11;
        public const int SM_CYICON = 12;
        public const int SM_CXSMICON = 49;
        public const int SM_CYSMICON = 50;
        public static IntPtr customSmallIconHandle = IntPtr.Zero;
        public static IntPtr customBigIconHandle = IntPtr.Zero;

        public const int SW_HIDE = 0;
        public const int SW_NORMAL = 1;
        public const int SW_SHOWMINIMIZED = 2;
        public const int SW_MAXIMIZE = 3;
        public const int SW_RESTORE = 9;

        public static Mutex singleMutex;
        public static NotifyIcon trayIcon;
        public static System.Windows.Forms.Timer monitorTimer;
        public static string appDir;
        public static string hubUrl = "http://localhost/zynth/";
        public static Process browserProc = null;
        public static IntPtr cachedBrowserHwnd = IntPtr.Zero;

        [STAThread]
        public static void Main(string[] args)
        {
            ZynthDb.NoErrorBoxes();
            appDir = AppDomain.CurrentDomain.BaseDirectory.TrimEnd('\\', '/');

            // The buttons in the dashboard: do one thing with the database, print the answer, close.
            if (args.Length == 2 && args[0] == "--db" && (args[1] == "start" || args[1] == "stop" || args[1] == "restart"))
            {
                ZynthDb.Result r = ZynthDb.Run(appDir, args[1], 60000, 90) ?? new ZynthDb.Result { Port = ZynthDb.ConfigPort(appDir), Message = "Launchpad is still busy with the database. Please try again in a moment." };
                try { using (Stream o = Console.OpenStandardOutput()) { byte[] b = new UTF8Encoding(false).GetBytes(r.ToJson()); o.Write(b, 0, b.Length); } } catch { }
                Environment.Exit(r.Ok ? 0 : 1);
            }

            SetProcessDPIAware();
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);

            // 1. Single instance check
            bool isNewInstance;
            singleMutex = new Mutex(true, "Global\\ZynthStack_SingleInstance_Mutex", out isNewInstance);
            if (!isNewInstance)
            {
                // Signal running instance to restore or launch window
                string cmdFlag = Path.Combine(appDir, "win_cmd.flag");
                try { File.WriteAllText(cmdFlag, "restore"); } catch { }
                return;
            }

            // 2. Clean up leftover flags & pids
            CleanupFlagFiles();

            // 3. Parse config.json if present
            string configPath = Path.Combine(appDir, "config.json");
            if (File.Exists(configPath))
            {
                try
                {
                    string json = File.ReadAllText(configPath);
                    int urlIdx = json.IndexOf("\"HubUrl\":");
                    if (urlIdx >= 0)
                    {
                        int start = json.IndexOf('"', urlIdx + 9) + 1;
                        int end = json.IndexOf('"', start);
                        if (start > 0 && end > start)
                        {
                            hubUrl = json.Substring(start, end - start).Trim();
                        }
                    }
                }
                catch { }
            }

            // 3b. Automatic Lock on File Tampering (installed copies)
            string tamperMsg = CheckIntegrityFast();
            if (!string.IsNullOrEmpty(tamperMsg))
            {
                StopServices();
                ShowTamperLockScreen(tamperMsg);
                Environment.Exit(1);
                return;
            }

            // 4. Start both servers. Opening Launchpad also ends an earlier "Stop All".
            ManualResetEvent dbReady = new ManualResetEvent(false);
            StartApache();
            ThreadPool.QueueUserWorkItem((state) => { try { StartDatabase("start"); } finally { dbReady.Set(); } });

            // 5. Setup Tray Icon
            SetupTrayIcon();

            // 6. Launch browser window in background thread once server responds
            ThreadPool.QueueUserWorkItem((state) => {
                WaitForServerReady(hubUrl, 45);
                dbReady.WaitOne(6000);   // so that the first page already shows the real state
                LaunchBrowserApp();
                // Pre-compile every WordPress site in the background so the first
                // "Open Site" click is fast instead of 30-70 seconds.
                LaunchSiteWarmup();
            });

            // 7. Setup Monitor Timer for IPC
            monitorTimer = new System.Windows.Forms.Timer();
            monitorTimer.Interval = 150;
            monitorTimer.Tick += MonitorTimer_Tick;
            monitorTimer.Start();

            // 8. Run message loop
            Application.Run();
        }

        private static void CleanupFlagFiles()
        {
            try
            {
                string stopFlag = Path.Combine(appDir, "stop.flag");
                if (File.Exists(stopFlag)) File.Delete(stopFlag);

                string cmdFlag = Path.Combine(appDir, "win_cmd.flag");
                if (File.Exists(cmdFlag)) File.Delete(cmdFlag);

                string stateFile = Path.Combine(appDir, "service_state.json");
                if (File.Exists(stateFile)) File.Delete(stateFile);
            }
            catch { }
        }

        private static bool IsProcessRunningFromDir(string procName, string expectedDir)
        {
            try
            {
                foreach (Process p in Process.GetProcessesByName(procName))
                {
                    try
                    {
                        string path = p.MainModule != null ? p.MainModule.FileName : "";
                        if (!string.IsNullOrEmpty(path) && path.StartsWith(expectedDir, StringComparison.OrdinalIgnoreCase))
                            return true;
                    }
                    catch { }
                }
            }
            catch { }
            return false;
        }

        private static int dbBusy, dbFails;
        private static DateTime dbNextTry = DateTime.MinValue;

        // what: "start", "restart" or "watch". Never call it on the window thread, it waits for the database.
        private static ZynthDb.Result StartDatabase(string what)
        {
            ZynthDb.Result r = null;
            try { r = ZynthDb.Run(appDir, what, what == "watch" ? 0 : 60000, 180); }
            catch (Exception ex) { r = new ZynthDb.Result { Message = ex.Message }; }
            if (r == null) return null;
            if (r.Ok) { dbFails = 0; dbNextTry = DateTime.MinValue; }
            else
            {
                // 1, 5, then every 15 minutes. The person can always press Start.
                dbFails++;
                dbNextTry = DateTime.UtcNow.AddMinutes(dbFails == 1 ? 1 : dbFails == 2 ? 5 : 15);
            }
            if (r.Ok && r.OldPort > 0) Tell(r.Message, ToolTipIcon.Info);
            if (!r.Ok && (dbFails == 1 || what != "watch")) Tell(r.Message, ToolTipIcon.Warning);
            return r;
        }

        private static void WatchDatabase()
        {
            if (DateTime.UtcNow < dbNextTry || Interlocked.CompareExchange(ref dbBusy, 1, 0) != 0) return;
            ThreadPool.QueueUserWorkItem((state) =>
            {
                try { if (!ZynthDb.StoppedByUser(appDir) && ZynthDb.Own(appDir, "mysqld").Count == 0) StartDatabase("watch"); }
                catch { }
                finally { Interlocked.Exchange(ref dbBusy, 0); }
            });
        }

        private static void Tell(string text, ToolTipIcon icon)
        {
            try { if (trayIcon != null) trayIcon.ShowBalloonTip(6000, "ZynthStack Launchpad", text.Length > 240 ? text.Substring(0, 240) : text, icon); } catch { }
        }

        public static void StartApache()
        {
            string phpDir = Path.Combine(appDir, "php");
            string apacheBin = Path.Combine(appDir, @"apache\bin");
            string extraPath = phpDir + ";" + apacheBin + ";" + Path.Combine(appDir, @"mysql\bin") + ";" + (Environment.GetEnvironmentVariable("PATH") ?? "");

            // PHP stops Apache when this folder is missing and another program with the same PHP is running
            try { Directory.CreateDirectory(Path.Combine(appDir, "temp", "opcache_cache")); } catch { }

            // Start Apache if our instance is not running
            try
            {
                string logsDir = Path.Combine(appDir, @"apache\logs");
                if (!Directory.Exists(logsDir)) Directory.CreateDirectory(logsDir);

                bool isRunning = IsProcessRunningFromDir("httpd", appDir + "\\");

                if (!isRunning)
                {
                    try { File.Delete(Path.Combine(logsDir, "httpd.pid")); } catch { }
                    string httpdExe = Path.Combine(appDir, @"apache\bin\httpd.exe");
                    if (File.Exists(httpdExe))
                    {
                        string apacheDir = Path.Combine(appDir, "apache").Replace('\\', '/');
                        ProcessStartInfo psi = new ProcessStartInfo();
                        psi.FileName = httpdExe;
                        psi.Arguments = "-d \"" + apacheDir + "\"";
                        psi.WorkingDirectory = Path.Combine(appDir, "apache");
                        psi.EnvironmentVariables["PATH"] = extraPath;
                        psi.CreateNoWindow = true;
                        psi.UseShellExecute = false;
                        psi.WindowStyle = ProcessWindowStyle.Hidden;
                        Process.Start(psi);
                    }
                }
            }
            catch { }
        }

        // Only programs that run from our own folder. XAMPP, Laragon and others use the same
        // program names, and closing their database could damage it.
        private static bool IsOurs(Process p)
        {
            try
            {
                string path = p.MainModule != null ? p.MainModule.FileName : "";
                return path.StartsWith(appDir + "\\", StringComparison.OrdinalIgnoreCase);
            }
            catch { return false; }
        }

        public static void KillZynthProcessesQuiet(string procName)
        {
            try
            {
                foreach (Process p in Process.GetProcessesByName(procName))
                {
                    try
                    {
                        if (!IsOurs(p)) continue;
                        p.Kill();
                        p.WaitForExit(1000);
                    }
                    catch { }
                }
            }
            catch { }
        }

        public static void StopServices()
        {
            // The database is asked to close by itself and gets time to write everything down.
            try { ZynthDb.Stop(appDir, 60); } catch { }
            KillZynthProcessesQuiet("httpd");
            try { File.Delete(Path.Combine(appDir, @"apache\logs\httpd.pid")); } catch { }
        }

        public static void RestartServices()
        {
            ThreadPool.QueueUserWorkItem((state) =>
            {
                KillZynthProcessesQuiet("httpd");
                try { File.Delete(Path.Combine(appDir, @"apache\logs\httpd.pid")); } catch { }
                StartApache();
                ZynthDb.Result r = StartDatabase("restart");
                WaitForServerReady(hubUrl, 20);
                bool web = IsProcessRunningFromDir("httpd", appDir + "\\");
                if (r != null && r.Ok && r.OldPort == 0) Tell(web ? "The web server and the database are running again." : "The database runs, but the web server did not start. Another program may use its port.", web ? ToolTipIcon.Info : ToolTipIcon.Warning);
            });
        }

        public static void LaunchSiteWarmup()
        {
            try
            {
                string phpExe = Path.Combine(appDir, @"php\php.exe");
                string script = Path.Combine(appDir, @"scripts\zynth_warmup.php");
                if (!File.Exists(phpExe) || !File.Exists(script)) return;
                ProcessStartInfo psi = new ProcessStartInfo();
                psi.FileName = phpExe;
                psi.Arguments = "-n \"" + script + "\"";
                psi.WorkingDirectory = appDir;
                psi.CreateNoWindow = true;
                psi.UseShellExecute = false;
                psi.WindowStyle = ProcessWindowStyle.Hidden;
                Process p = Process.Start(psi);
                try { if (p != null) p.PriorityClass = ProcessPriorityClass.BelowNormal; } catch { }
            }
            catch { }
        }

        private static void WaitForServerReady(string url, int maxTries)
        {
            for (int i = 0; i < maxTries; i++)
            {
                try
                {
                    HttpWebRequest req = (HttpWebRequest)WebRequest.Create(url);
                    req.Timeout = 1000;
                    req.Method = "GET";
                    using (HttpWebResponse resp = (HttpWebResponse)req.GetResponse())
                    {
                        if ((int)resp.StatusCode >= 200 && (int)resp.StatusCode < 400) return;
                    }
                }
                catch { }
                Thread.Sleep(200);
            }
        }

        public static void LaunchBrowserApp()
        {
            try
            {
                // If existing window is already open and valid, foreground it
                IntPtr existingHwnd = FindZynthWindow();
                if (existingHwnd != IntPtr.Zero && IsWindow(existingHwnd))
                {
                    cachedBrowserHwnd = existingHwnd;
                    ShowWindow(existingHwnd, SW_RESTORE);
                    SetForegroundWindow(existingHwnd);
                    return;
                }

                cachedBrowserHwnd = IntPtr.Zero;

                string chrome = @"C:\Program Files\Google\Chrome\Application\chrome.exe";
                if (!File.Exists(chrome)) chrome = @"C:\Program Files (x86)\Google\Chrome\Application\chrome.exe";

                string edge = @"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe";
                if (!File.Exists(edge)) edge = @"C:\Program Files\Microsoft\Edge\Application\msedge.exe";

                string browser = File.Exists(chrome) ? chrome : (File.Exists(edge) ? edge : null);

                if (browser != null)
                {
                    ProcessStartInfo psi = new ProcessStartInfo();
                    psi.FileName = browser;
                    psi.Arguments = "--new-window --app=" + hubUrl;
                    psi.UseShellExecute = false;
                    browserProc = Process.Start(psi);
                }
                else
                {
                    Process.Start(hubUrl);
                }
            }
            catch
            {
                try { Process.Start(hubUrl); } catch { }
            }
        }

        public static IntPtr FindZynthWindow()
        {
            IntPtr found = IntPtr.Zero;
            EnumWindows((hWnd, lParam) => {
                if (!IsWindowVisible(hWnd)) return true;

                StringBuilder cb = new StringBuilder(256);
                GetClassName(hWnd, cb, 256);
                string cls = cb.ToString();

                if (cls.IndexOf("Chrome_WidgetWin", StringComparison.OrdinalIgnoreCase) >= 0)
                {
                    StringBuilder tb = new StringBuilder(256);
                    GetWindowText(hWnd, tb, 256);
                    string title = tb.ToString();

                    if ((title.StartsWith("ZynthStack Launchpad", StringComparison.OrdinalIgnoreCase)
                         || title.StartsWith("Zynth Stack", StringComparison.OrdinalIgnoreCase)) // LEGACY-TITLE: pre-2.6 window title, keep for upgrades
                        && title.IndexOf(" - Google Chrome", StringComparison.OrdinalIgnoreCase) < 0
                        && title.IndexOf(" - Microsoft Edge", StringComparison.OrdinalIgnoreCase) < 0
                        && title.IndexOf(" - Microsoft\u200B Edge", StringComparison.OrdinalIgnoreCase) < 0)
                    {
                        found = hWnd;
                        ApplyWindowIcon(hWnd);
                        return false;
                    }
                }
                return true;
            }, IntPtr.Zero);

            return found;
        }

        public static void ApplyWindowIcon(IntPtr hWnd)
        {
            if (hWnd == IntPtr.Zero) return;
            try
            {
                if (customSmallIconHandle == IntPtr.Zero || customBigIconHandle == IntPtr.Zero)
                {
                    string icoPath = Path.Combine(appDir, "zynth_logo_v2.ico");
                    if (!File.Exists(icoPath)) icoPath = Path.Combine(appDir, "zynth_icon.ico");
                    if (File.Exists(icoPath))
                    {
                        int bigW = Math.Max(32, GetSystemMetrics(SM_CXICON));
                        int bigH = Math.Max(32, GetSystemMetrics(SM_CYICON));
                        int smW = Math.Max(16, GetSystemMetrics(SM_CXSMICON));
                        int smH = Math.Max(16, GetSystemMetrics(SM_CYSMICON));
                        customBigIconHandle = LoadImage(IntPtr.Zero, icoPath, IMAGE_ICON, bigW, bigH, LR_LOADFROMFILE);
                        customSmallIconHandle = LoadImage(IntPtr.Zero, icoPath, IMAGE_ICON, smW, smH, LR_LOADFROMFILE);
                        if (customBigIconHandle == IntPtr.Zero)
                            customBigIconHandle = new Icon(icoPath, new Size(bigW, bigH)).Handle;
                        if (customSmallIconHandle == IntPtr.Zero)
                            customSmallIconHandle = new Icon(icoPath, new Size(smW, smH)).Handle;
                    }
                }
                if (customBigIconHandle != IntPtr.Zero)
                    SendMessage(hWnd, WM_SETICON, new IntPtr(1), customBigIconHandle);
                if (customSmallIconHandle != IntPtr.Zero)
                    SendMessage(hWnd, WM_SETICON, new IntPtr(0), customSmallIconHandle);
            }
            catch { }
        }

        private static void SetupTrayIcon()
        {
            try
            {
                trayIcon = new NotifyIcon();
                string icoPath = Path.Combine(appDir, "app.ico");
                if (File.Exists(icoPath))
                {
                    try { trayIcon.Icon = new Icon(icoPath); }
                    catch { trayIcon.Icon = SystemIcons.Application; }
                }
                else
                {
                    trayIcon.Icon = SystemIcons.Application;
                }

                trayIcon.Text = "ZynthStack Launchpad";
                trayIcon.Visible = true;

                ContextMenuStrip menu = new ContextMenuStrip();
                ToolStripMenuItem openItem = new ToolStripMenuItem("Open ZynthStack Launchpad", null, (s, e) => {
                    LaunchBrowserApp();
                });
                openItem.Font = new Font(openItem.Font, FontStyle.Bold);

                ToolStripMenuItem restartItem = new ToolStripMenuItem("Restart Services (Apache & MySQL)", null, (s, e) => RestartServices());
                ToolStripMenuItem webrootItem = new ToolStripMenuItem("Open Webroot Folder (htdocs)", null, (s, e) => OpenFolder(Path.Combine(appDir, "htdocs")));
                ToolStripMenuItem pmaItem = new ToolStripMenuItem("Open phpMyAdmin", null, (s, e) => Process.Start(hubUrl.Replace("/zynth/", "/phpmyadmin/")));
                ToolStripSeparator sep = new ToolStripSeparator();
                ToolStripMenuItem exitItem = new ToolStripMenuItem("Exit ZynthStack Launchpad", null, (s, e) => ExitApplication());

                menu.Items.AddRange(new ToolStripItem[] { openItem, restartItem, webrootItem, pmaItem, sep, exitItem });
                trayIcon.ContextMenuStrip = menu;

                trayIcon.DoubleClick += (s, e) => {
                    LaunchBrowserApp();
                };
            }
            catch { }
        }

        private static int watchdogTickCounter = 0;

        private static void MonitorTimer_Tick(object sender, EventArgs e)
        {
            // 1. Check stop.flag
            string stopFlag = Path.Combine(appDir, "stop.flag");
            if (File.Exists(stopFlag))
            {
                ExitApplication();
                return;
            }

            // 1b. Self-healing service watchdog every ~3 seconds (20 * 150ms)
            watchdogTickCounter++;
            if (watchdogTickCounter >= 20)
            {
                watchdogTickCounter = 0;
                StartApache();
                WatchDatabase();
            }

            // 2. Check win_cmd.flag for signals
            string cmdFlag = Path.Combine(appDir, "win_cmd.flag");
            if (File.Exists(cmdFlag))
            {
                try
                {
                    string cmd = File.ReadAllText(cmdFlag).Trim().ToLowerInvariant();
                    File.Delete(cmdFlag);

                    if (cmd == "restore" || cmd == "open" || cmd == "launch")
                    {
                        CleanupFlagFiles();
                        StartApache();
                        IntPtr hwnd = FindZynthWindow();
                        if (hwnd != IntPtr.Zero && IsWindow(hwnd))
                        {
                            cachedBrowserHwnd = hwnd;
                            ShowWindow(hwnd, SW_RESTORE);
                            SetForegroundWindow(hwnd);
                        }
                        else
                        {
                            // Window is closed! Launch it!
                            LaunchBrowserApp();
                        }
                    }
                    else if (cmd == "close" || cmd == "exit")
                    {
                        ExitApplication();
                    }
                    else
                    {
                        if (cachedBrowserHwnd == IntPtr.Zero || !IsWindow(cachedBrowserHwnd))
                        {
                            cachedBrowserHwnd = FindZynthWindow();
                        }

                        if (cachedBrowserHwnd != IntPtr.Zero && IsWindow(cachedBrowserHwnd))
                        {
                            if (cmd == "min" || cmd == "minimize")
                            {
                                ShowWindow(cachedBrowserHwnd, SW_SHOWMINIMIZED);
                            }
                            else if (cmd == "max" || cmd == "maximize")
                            {
                                if (IsZoomed(cachedBrowserHwnd))
                                {
                                    ShowWindow(cachedBrowserHwnd, SW_RESTORE);
                                }
                                else
                                {
                                    ShowWindow(cachedBrowserHwnd, SW_MAXIMIZE);
                                }
                            }
                        }
                    }
                }
                catch { }
            }
        }

        public static void OpenFolder(string path)
        {
            try { Process.Start("explorer.exe", path); } catch { }
        }

        public static void ExitApplication()
        {
            if (monitorTimer != null)
            {
                monitorTimer.Stop();
                monitorTimer.Dispose();
                monitorTimer = null;
            }
            if (trayIcon != null)
            {
                trayIcon.Visible = false;
                trayIcon.Dispose();
                trayIcon = null;
            }

            try
            {
                if (cachedBrowserHwnd != IntPtr.Zero && IsWindow(cachedBrowserHwnd))
                {
                    ShowWindow(cachedBrowserHwnd, SW_HIDE);
                }
            }
            catch { }

            try
            {
                if (browserProc != null && !browserProc.HasExited)
                {
                    browserProc.Kill();
                }
            }
            catch { }

            StopServices();
            CleanupFlagFiles();

            if (singleMutex != null)
            {
                try { singleMutex.ReleaseMutex(); } catch { }
                singleMutex.Dispose();
                singleMutex = null;
            }

            Application.Exit();
            Environment.Exit(0);
        }

        private static string ComputeSha256Hex(string filePath)
        {
            if (!File.Exists(filePath)) return "";
            using (SHA256 sha = SHA256.Create())
            using (FileStream fs = File.OpenRead(filePath))
            {
                byte[] hash = sha.ComputeHash(fs);
                StringBuilder sb = new StringBuilder(64);
                foreach (byte b in hash) sb.Append(b.ToString("x2"));
                return sb.ToString();
            }
        }

        private static string CheckIntegrityFast()
        {
            try
            {
                bool isInstalled = File.Exists(Path.Combine(appDir, "zynth_license.json")) || File.Exists(Path.Combine(appDir, "integrity_manifest.json"));
                if (!isInstalled) return null;

                string manifestPath = Path.Combine(appDir, "integrity_manifest.json");
                if (!File.Exists(manifestPath))
                {
                    return "Missing integrity_manifest.json";
                }

                string manifestTxt = File.ReadAllText(manifestPath, Encoding.UTF8);
                MatchCollection matches = Regex.Matches(manifestTxt, "\"([^\"]+)\"\\s*:\\s*\"([a-fA-F0-9]{64})\"");
                foreach (Match m in matches)
                {
                    string rel = m.Groups[1].Value.Replace("\\\\", "\\");
                    string expected = m.Groups[2].Value.ToLowerInvariant();
                    string actual = ComputeSha256Hex(Path.Combine(appDir, rel)).ToLowerInvariant();
                    if (string.IsNullOrEmpty(actual) || actual != expected)
                    {
                        return (string.IsNullOrEmpty(actual) ? "Deleted file: " : "Modified file: ") + rel;
                    }
                }
            }
            catch { }
            return null;
        }

        private static void ShowTamperLockScreen(string reason)
        {
            try
            {
                Application.EnableVisualStyles();
                Form f = new Form();
                f.Text = "Launchpad needs a repair";
                f.Size = new Size(520, 270);
                f.StartPosition = FormStartPosition.CenterScreen;
                f.FormBorderStyle = FormBorderStyle.FixedDialog;
                f.MaximizeBox = false;
                f.MinimizeBox = false;
                f.BackColor = Color.FromArgb(247, 245, 255);
                f.ForeColor = Color.FromArgb(22, 18, 51);
                f.Font = new Font("Segoe UI", 10f);

                Label lblTitle = new Label
                {
                    Text = "Launchpad needs a repair",
                    Font = new Font("Segoe UI", 14f, FontStyle.Bold),
                    ForeColor = Color.FromArgb(22, 18, 51),
                    AutoSize = true,
                    Location = new Point(24, 22)
                };
                Label lblBody = new Label
                {
                    Text = "One of the program's own files was changed or damaged, so Launchpad did not start.\r\n\r\n"
                         + "File: " + reason + "\r\n\r\n"
                         + "Install Launchpad again into the same folder to repair it.\r\n"
                         + "Your websites and databases stay where they are.",
                    ForeColor = Color.FromArgb(90, 85, 122),
                    Size = new Size(460, 125),
                    Location = new Point(24, 60)
                };
                Button btnOk = new Button
                {
                    Text = "Close",
                    BackColor = Color.FromArgb(108, 75, 255),
                    ForeColor = Color.White,
                    FlatStyle = FlatStyle.Flat,
                    Size = new Size(110, 34),
                    Location = new Point(372, 186)
                };
                btnOk.FlatAppearance.BorderSize = 0;
                btnOk.Click += (s, e) => f.Close();

                f.Controls.AddRange(new Control[] { lblTitle, lblBody, btnOk });
                f.ShowDialog();
            }
            catch { }
        }
    }
}
