using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;

namespace ZynthStack
{
    // Starts, stops and checks Launchpad's own database. The installer, the window program and the
    // buttons in the dashboard all use this file, so all of them tell the same truth.
    public static class ZynthDb
    {
        public class Result
        {
            public bool Ok;
            public string Message = "";
            public int Port;
            public int OldPort;         // not 0 when the database moved to another port
            public bool OldFormat;      // files of MariaDB 10.4 or older that were not closed properly
            public string ToJson()
            {
                return "{\"ok\":" + (Ok ? "true" : "false") + ",\"port\":" + Port + ",\"moved\":" + (OldPort > 0 ? "true" : "false") +
                    ",\"message\":\"" + Message.Replace("\\", "\\\\").Replace("\"", "\\\"").Replace("\r", " ").Replace("\n", " ").Replace("\t", " ") + "\",\"at\":\"" + DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + "\"}";
            }
        }

        // ---------- small Windows helpers ----------

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct STARTUPINFO
        {
            public int cb; public string r1, desktop, title; public int x, y, xs, ys, xc, yc, fill, flags; public short show, r2; public IntPtr r3, si, so, se;
        }
        [StructLayout(LayoutKind.Sequential)]
        private struct PROCESS_INFORMATION { public IntPtr hProcess, hThread; public int pid, tid; }

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CreateProcessW(string app, StringBuilder cmd, IntPtr pa, IntPtr ta, bool inherit, uint flags, IntPtr env, string dir, ref STARTUPINFO si, out PROCESS_INFORMATION pi);
        [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr h);
        [DllImport("kernel32.dll")] private static extern uint WaitForSingleObject(IntPtr h, uint ms);
        [DllImport("kernel32.dll")] private static extern bool GetExitCodeProcess(IntPtr h, out uint code);
        [DllImport("kernel32.dll")] private static extern uint SetErrorMode(uint mode);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern IntPtr CreateFileW(string name, uint access, uint share, IntPtr sec, uint disp, uint flags, IntPtr tmpl);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern uint GetFinalPathNameByHandleW(IntPtr h, StringBuilder path, uint len, uint flags);

        // Programs started from here report a missing file to us, not in a Windows message box.
        public static void NoErrorBoxes() { try { SetErrorMode(1 | 2); } catch { } }

        // The real place of a file or folder. Two names can point to the same installation.
        public static string RealPath(string path)
        {
            IntPtr h = CreateFileW(path, 0, 7, IntPtr.Zero, 3, 0x02000000, IntPtr.Zero);
            if (h == new IntPtr(-1)) return path;
            try
            {
                StringBuilder sb = new StringBuilder(1024);
                uint n = GetFinalPathNameByHandleW(h, sb, 1024, 0);
                if (n == 0 || n > 1023) return path;
                string s = sb.ToString();
                return s.StartsWith(@"\\?\") && !s.StartsWith(@"\\?\UNC") ? s.Substring(4) : path;
            }
            finally { CloseHandle(h); }
        }

        public static List<Process> Own(string root, string name)
        {
            List<Process> own = new List<Process>();
            string real = null;
            foreach (Process p in Process.GetProcessesByName(name))
            {
                try
                {
                    string f = p.MainModule.FileName;
                    if (!f.StartsWith(root + "\\", StringComparison.OrdinalIgnoreCase))
                    {
                        if (real == null) real = RealPath(root) + "\\";
                        if (!RealPath(f).StartsWith(real, StringComparison.OrdinalIgnoreCase)) continue;
                    }
                    if (!p.HasExited) own.Add(p);
                }
                catch { }
            }
            return own;
        }

        public static bool IsPortFree(int port)
        {
            try
            {
                foreach (IPEndPoint ep in IPGlobalProperties.GetIPGlobalProperties().GetActiveTcpListeners())
                    if (ep.Port == port) return false;
                TcpListener l = new TcpListener(IPAddress.Loopback, port);
                l.Start();
                l.Stop();
                return true;
            }
            catch { return false; }
        }

        // A database sends a greeting by itself. Another program on the same port does not.
        public static bool Answers(int port)
        {
            try
            {
                using (TcpClient c = new TcpClient())
                {
                    IAsyncResult a = c.BeginConnect(IPAddress.Loopback, port, null, null);
                    if (!a.AsyncWaitHandle.WaitOne(700)) return false;
                    c.EndConnect(a);
                    c.ReceiveTimeout = 1500;
                    byte[] b = new byte[5];
                    int n = 0;
                    while (n < 5) { int r = c.GetStream().Read(b, n, 5 - n); if (r <= 0) return false; n += r; }
                    return b[4] == 10 || b[4] == 255;
                }
            }
            catch { return false; }
        }

        private static string Data(string root) { return Path.Combine(root, "mysql", "data"); }
        private static string LogFile(string root) { return Path.Combine(Data(root), "mysql_error.log"); }
        public static string StatusFile(string root) { return Path.Combine(root, "temp", "db_status.json"); }

        public static int ConfigPort(string root)
        {
            try
            {
                Match m = Regex.Match(File.ReadAllText(Path.Combine(root, "config.json")), "\"MysqlPort\"\\s*:\\s*(\\d+)");
                int p;
                if (m.Success && int.TryParse(m.Groups[1].Value, out p) && p > 0 && p <= 65535) return p;
            }
            catch { }
            return 3306;
        }

        // true while any program holds the database files
        private static bool DataInUse(string root)
        {
            string f = Path.Combine(Data(root), "ibdata1");
            if (!File.Exists(f)) return false;
            try { using (new FileStream(f, FileMode.Open, FileAccess.Read, FileShare.None)) return false; }
            catch (IOException) { return true; }
            catch { return false; }
        }

        // ---------- what the person wants: Stop All stays stopped ----------

        public static bool StoppedByUser(string root)
        {
            try { return Regex.IsMatch(File.ReadAllText(Path.Combine(root, "zynth_daemons.json")), "\"mysql\"\\s*:\\s*false", RegexOptions.IgnoreCase); }
            catch { return false; }
        }

        public static void SetWanted(string root, bool on)
        {
            try { File.WriteAllText(Path.Combine(root, "zynth_daemons.json"), "{\r\n    \"apache\": true,\r\n    \"mysql\": " + (on ? "true" : "false") + ",\r\n    \"php\": true\r\n}"); }
            catch { }
        }

        // ---------- start ----------

        private static Mutex Lock(string root)
        {
            using (MD5 md5 = MD5.Create())
                return new Mutex(false, "Local\\ZynthDb_" + BitConverter.ToString(md5.ComputeHash(Encoding.UTF8.GetBytes(RealPath(root).ToLowerInvariant()))).Replace("-", ""));
        }

        // null when another part of Launchpad is busy with the database right now
        public static Result Run(string root, string what, int waitForLockMs, int startSeconds)
        {
            using (Mutex m = Lock(root))
            {
                bool got;
                try { got = m.WaitOne(waitForLockMs); } catch (AbandonedMutexException) { got = true; }
                if (!got) return null;
                try
                {
                    if (what == "watch") return StoppedByUser(root) ? null : Save(root, Start(root, startSeconds));
                    if (what == "stop") { SetWanted(root, false); return Save(root, Stop(root, 45)); }
                    SetWanted(root, true);
                    if (what == "restart")
                    {
                        Result s = Stop(root, 45);
                        if (!s.Ok) return Save(root, s);
                    }
                    return Save(root, Start(root, startSeconds));
                }
                finally { m.ReleaseMutex(); }
            }
        }

        private static Result Save(string root, Result r)
        {
            try { Directory.CreateDirectory(Path.Combine(root, "temp")); File.WriteAllText(StatusFile(root), r.ToJson(), new UTF8Encoding(false)); } catch { }
            return r;
        }

        public static Result Start(string root, int seconds)
        {
            Result r = new Result { Port = ConfigPort(root) };
            string bin = Path.Combine(root, "mysql", "bin"), exe = Path.Combine(bin, "mysqld.exe"), ini = IniFile(root);
            if (!File.Exists(exe) || !File.Exists(ini)) { r.Message = "Files of the database are missing. Please run the Launchpad installer again. Your websites stay."; return r; }
            Stopwatch t = Stopwatch.StartNew();

            if (DataInUse(root))
            {
                // It runs already, or it is just starting or closing.
                while (t.Elapsed.TotalSeconds < seconds && DataInUse(root))
                {
                    if (Answers(r.Port)) { r.Ok = true; r.Message = "The database is running."; return r; }
                    if (Own(root, "mysqld").Count == 0 && t.Elapsed.TotalSeconds > 6) { r.Message = "Another program has the database files open, for example a backup or an antivirus program. Close it and try again."; return r; }
                    Thread.Sleep(250);
                }
                if (DataInUse(root)) { r.Message = "The database is still getting ready. After a sudden shutdown this can take a few minutes. Please try again soon."; return r; }
            }

            if (!IsPortFree(r.Port))
            {
                int free = Enumerable.Range(3306, 60).FirstOrDefault(IsPortFree);
                if (free == 0) { r.Message = "Another program uses port " + r.Port + ", and no other port is free. Restart the PC and try again."; return r; }
                r.OldPort = r.Port;
                r.Port = free;
                ChangePort(root, r.OldPort, free);
            }
            try { foreach (string f in Directory.GetFiles(Data(root), "*.pid")) File.Delete(f); } catch { }

            long from = 0;
            try { from = new FileInfo(LogFile(root)).Length; } catch { }
            STARTUPINFO si = new STARTUPINFO();
            si.cb = Marshal.SizeOf(typeof(STARTUPINFO));
            PROCESS_INFORMATION pi;
            // No handles are passed on, so nobody waits for the output of a program that keeps running.
            if (!CreateProcessW(exe, new StringBuilder("\"" + exe + "\" \"--defaults-file=" + ini + "\""), IntPtr.Zero, IntPtr.Zero, false, 0x08000000, IntPtr.Zero, Path.Combine(root, "mysql"), ref si, out pi))
            {
                r.Message = "Windows did not start the database (code " + Marshal.GetLastWin32Error() + "). An antivirus program may block it.";
                return r;
            }
            CloseHandle(pi.hThread);
            try
            {
                while (true)
                {
                    bool ended = WaitForSingleObject(pi.hProcess, 200) == 0;
                    if (!ended && Answers(r.Port)) { ended = WaitForSingleObject(pi.hProcess, 500) == 0; if (!ended) break; }
                    if (ended)
                    {
                        uint code;
                        GetExitCodeProcess(pi.hProcess, out code);
                        Explain(r, code, NewLog(root, from));
                        return r;
                    }
                    if (t.Elapsed.TotalSeconds > seconds) { r.Message = "The database is still getting ready. After a sudden shutdown this can take a few minutes. Please try again soon."; return r; }
                }
            }
            finally { CloseHandle(pi.hProcess); }
            r.Ok = true;
            r.Message = r.OldPort == 0 ? "The database is running." : "The database is running. Another program uses port " + r.OldPort + ", so it moved to port " + r.Port + ". Your WordPress websites were changed to the new port. If you wrote a PHP website yourself, use port " + r.Port + " there.";
            return r;
        }

        private static string IniFile(string root)
        {
            string a = Path.Combine(root, "mysql", "bin", "my.ini");
            return File.Exists(a) ? a : Path.Combine(root, "mysql", "my.ini");
        }

        private static string NewLog(string root, long from)
        {
            try
            {
                using (FileStream f = new FileStream(LogFile(root), FileMode.Open, FileAccess.Read, FileShare.ReadWrite))
                {
                    if (from > f.Length) from = 0;
                    f.Seek(Math.Max(from, f.Length - 60000), SeekOrigin.Begin);
                    using (StreamReader r = new StreamReader(f)) return r.ReadToEnd();
                }
            }
            catch { return ""; }
        }

        private static void Explain(Result r, uint code, string log)
        {
            // files of 10.4 and older can only be closed by 10.4
            Match old = Regex.Match(log, @"redo log was created with (?:MariaDB |MySQL )?(\d+)\.(\d+)");
            if (Regex.IsMatch(log, "Upgrade after a crash is not supported"))
            {
                r.OldFormat = !old.Success || old.Groups[1].Value == "10" && int.Parse(old.Groups[2].Value) <= 4;
                r.Message = "Your databases come from an older version and were not closed properly. Run the Launchpad installer again. It repairs them.";
            }
            else if (code == 0xC0000135 || code == 0xC0000139) r.Message = "A Windows file that the database needs is missing. Please install all Windows updates, then run the Launchpad installer again.";
            else if (Regex.IsMatch(log, "10048|Do you already have another server running")) r.Message = "Another program uses port " + r.Port + ". Please press Start again.";
            else if (Regex.IsMatch(log, @"error number 112|No space left|Errcode: 28|disk is full", RegexOptions.IgnoreCase)) r.Message = "The drive is full. Free some space and press Start again.";
            else if (Regex.IsMatch(log, @"error number (32|33)\b|being used by another process", RegexOptions.IgnoreCase)) r.Message = "Another program has the database files open, for example a backup or an antivirus program. Close it and press Start again.";
            else if (Regex.IsMatch(log, @"error number 5\b|Errcode: 13|Access is denied|Permission denied", RegexOptions.IgnoreCase)) r.Message = "Windows does not let the database write into its folder. Check that the folder is not read-only and that no antivirus program blocks it.";
            else if (Regex.IsMatch(log, @"ib_logfile0 was not found|corrupt|Missing FILE_|registration as a STORAGE ENGINE failed", RegexOptions.IgnoreCase)) r.Message = "The database files are damaged or not complete. Do not delete anything: safety copies may be in the backups folder of Launchpad. The database log shows the details.";
            else
            {
                string last = log.Split('\n').LastOrDefault(l => l.Contains("[ERROR]") && !l.Contains("Aborting"));
                r.Message = last == null ? "The database closed again right after the start (code " + code.ToString("X") + "). The database log may show more." : "The database did not start: " + last.Substring(last.IndexOf("[ERROR]") + 7).Trim();
            }
        }

        // ---------- stop ----------

        public static Result Stop(string root, int seconds)
        {
            Result r = new Result { Port = ConfigPort(root) };
            Stopwatch t = Stopwatch.StartNew();
            string admin = Path.Combine(root, "mysql", "bin", "mysqladmin.exe");
            if (Own(root, "mysqld").Count > 0)
            {
                int limit = seconds;
                if (!File.Exists(admin) || Tool(admin, "--no-defaults -h 127.0.0.1 -P " + r.Port + " --connect-timeout=3 -u root shutdown", 15000) != 0) limit = Math.Min(15, seconds);
                while (t.Elapsed.TotalSeconds < limit && Own(root, "mysqld").Count > 0) Thread.Sleep(150);
                foreach (Process p in Own(root, "mysqld")) { try { p.Kill(); p.WaitForExit(5000); } catch { } }
            }
            r.Ok = Own(root, "mysqld").Count == 0;
            r.Message = r.Ok ? "The database is stopped." : "Windows did not let Launchpad stop the database. Restart the PC and try again.";
            try { if (r.Ok) foreach (string f in Directory.GetFiles(Data(root), "*.pid")) File.Delete(f); } catch { }
            return r;
        }

        private static int Tool(string exe, string args, int ms)
        {
            try
            {
                using (Process p = Process.Start(new ProcessStartInfo(exe, args) { UseShellExecute = false, CreateNoWindow = true }))
                {
                    if (p.WaitForExit(ms)) return p.ExitCode;
                    try { p.Kill(); } catch { }
                }
            }
            catch { }
            return -1;
        }

        // ---------- repair of old files ----------

        // Opens the files once with MariaDB 10.4, lets it finish its open work and closes them properly.
        // It runs without a port and is only used by the installer, after the safety copy.
        public static bool RepairOldFiles(string root, out string detail)
        {
            string dir = Path.Combine(root, "mysql", "repair"), exe = Path.Combine(dir, "mysqld104.exe"), log = Path.Combine(root, "temp", "db_repair.log");
            detail = "";
            if (!File.Exists(exe)) { detail = "The repair program is missing."; return false; }
            Directory.CreateDirectory(Path.Combine(root, "temp"));
            try { File.Delete(log); } catch { }
            string f = dir.Replace('\\', '/');
            ProcessStartInfo i = new ProcessStartInfo(exe, "--no-defaults --bootstrap --skip-grant-tables \"--basedir=" + f + "\" \"--lc-messages-dir=" + f + "/share\" \"--datadir=" + Data(root).Replace('\\', '/') +
                "\" --innodb-use-native-aio=0 --innodb-buffer-pool-size=256M --innodb-fast-shutdown=0 \"--log-error=" + log.Replace('\\', '/') + "\"") { UseShellExecute = false, CreateNoWindow = true, RedirectStandardInput = true };
            using (Process p = Process.Start(i))
            {
                p.StandardInput.Close();
                if (!p.WaitForExit(30 * 60 * 1000)) { try { p.Kill(); } catch { } detail = "It took too long."; return false; }
                if (p.ExitCode == 0) return true;
                try { detail = File.ReadAllLines(log).LastOrDefault(l => l.Contains("[ERROR]") && !l.Contains("Aborting")) ?? "code " + p.ExitCode; } catch { detail = "code " + p.ExitCode; }
                return false;
            }
        }

        // ---------- another port ----------

        // Changes every place that names the port, also the WordPress websites that use this database.
        public static void ChangePort(string root, int from, int to)
        {
            Encoding raw = Encoding.GetEncoding(28591);   // keeps every byte of the file as it is
            Change(Path.Combine(root, "config.json"), raw, s => Regex.Replace(s, "(\"MysqlPort\"\\s*:\\s*)\\d+", "${1}" + to));
            foreach (string ini in new[] { Path.Combine(root, "mysql", "my.ini"), Path.Combine(root, "mysql", "bin", "my.ini") })
                Change(ini, raw, s => Regex.IsMatch(s, @"(?m)^port\s*=") ? Regex.Replace(s, @"(?m)^port\s*=\s*\d+", "port=" + to) : s.Replace("[mysqld]", "[mysqld]\r\nport=" + to));
            Change(Path.Combine(root, "htdocs", "phpmyadmin", "config.inc.php"), raw, s => Regex.Replace(s, @"(\['port'\]\s*=\s*')\d*'", "${1}" + to + "'"));
            string www = Path.Combine(root, "htdocs");
            if (!Directory.Exists(www)) return;
            string host = "127.0.0.1" + (to == 3306 ? "" : ":" + to);
            foreach (string dir in new[] { www }.Concat(Directory.GetDirectories(www)))
                Change(Path.Combine(dir, "wp-config.php"), raw, s => Regex.Replace(s, @"(define\s*\(\s*['""]DB_HOST['""]\s*,\s*['""])(?:localhost|127\.0\.0\.1)(?::(\d+))?(['""])",
                    m => (m.Groups[2].Success ? m.Groups[2].Value : "3306") == from.ToString() ? m.Groups[1].Value + host + m.Groups[3].Value : m.Value));
        }

        private static void Change(string file, Encoding enc, Func<string, string> edit)
        {
            try
            {
                if (!File.Exists(file)) return;
                string a = File.ReadAllText(file, enc), b = edit(a);
                if (a == b) return;
                string tmp = file + ".zynth-new";
                File.WriteAllText(tmp, b, enc);
                File.Replace(tmp, file, null);
            }
            catch { }
        }
    }
}
