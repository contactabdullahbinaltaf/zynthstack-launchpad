using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.IO.Compression;
using System.Linq;
using System.Net;
using System.Net.Sockets;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using System.Threading.Tasks;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Documents;
using System.Windows.Input;
using System.Windows.Markup;
using System.Windows.Media;
using System.Windows.Media.Animation;
using System.Windows.Media.Imaging;
using System.Windows.Shapes;
using Path = System.IO.Path;
using ZynthDb = ZynthStack.ZynthDb;

[assembly: AssemblyTitle("ZynthStack Launchpad Setup")]
[assembly: AssemblyProduct("ZynthStack Launchpad")]
[assembly: AssemblyCompany("ZynthStack")]
[assembly: AssemblyVersion("2.7.1.0")]
[assembly: AssemblyFileVersion("2.7.1.0")]

namespace ZynthStackInstaller
{
    static class Program
    {
        [STAThread]
        static void Main(string[] args)
        {
            ZynthDb.NoErrorBoxes();
            string upgradePath = null;
            for (int i = 0; i < args.Length - 1; i++)
            {
                if (args[i].Equals("--upgrade", StringComparison.OrdinalIgnoreCase) || args[i].Equals("/UPGRADE", StringComparison.OrdinalIgnoreCase))
                {
                    upgradePath = args[i + 1].Trim().Trim('"');
                    break;
                }
            }
            new Application().Run(new SetupWindow(upgradePath).Window);
        }
    }

    // Everything that touches the disk. It knows nothing about the window.
    public class Engine
    {
        public const string InstallerVersion = "2.7.1";
        public int allocatedHttpPort = 80;
        public int allocatedMysqlPort = 3306;
        public bool Shortcuts = true;
        public bool Defender = false;
        public Action<int, string> OnProgress = delegate { };
        public Action<string> OnLog = delegate { };

        private void LogLine(string msg) { OnLog(msg); }
        private void SetProgress(int pct, string status) { OnProgress(pct, status); }

        public static bool IsPortFree(int port) { return ZynthDb.IsPortFree(port); }

        public void ChoosePorts()
        {
            // websites use 8081 and up, so those numbers stay free for them
            allocatedHttpPort = new[] { 80, 8080, 8070, 8071, 8072, 8073, 8074, 8075 }.FirstOrDefault(IsPortFree);
            if (allocatedHttpPort == 0) allocatedHttpPort = 8080;
            allocatedMysqlPort = Enumerable.Range(3306, 40).FirstOrDefault(IsPortFree);
            if (allocatedMysqlPort == 0) allocatedMysqlPort = 3307;
        }

        // An older Launchpad on this PC, so that it is updated and not installed a second time. null = none.
        public static string FindLaunchpad()
        {
            List<string> dirs = new List<string>();
            foreach (Environment.SpecialFolder sf in new[] { Environment.SpecialFolder.DesktopDirectory, Environment.SpecialFolder.Programs })
                foreach (string lnk in new[] { "ZynthStack Launchpad.lnk", "ZynthStack Launchpad\\ZynthStack Launchpad.lnk", "Zynth Stack.lnk", "Zynth Stack\\Zynth Stack.lnk" })
                {
                    try
                    {
                        string f = Path.Combine(Environment.GetFolderPath(sf), lnk);
                        if (!File.Exists(f)) continue;
                        dynamic shell = Activator.CreateInstance(Type.GetTypeFromProgID("WScript.Shell"));
                        dirs.Add(Path.GetDirectoryName((string)shell.CreateShortcut(f).TargetPath));
                    }
                    catch { }
                }
            dirs.AddRange(new[] { "C:\\ZynthStack", "C:\\Zynth_Stack", "C:\\Orion_Studio" });
            return dirs.FirstOrDefault(d => !string.IsNullOrEmpty(d) && IsLaunchpad(d));
        }

        public static bool IsLaunchpad(string dir)
        {
            try
            {
                return Directory.Exists(dir) && (File.Exists(Path.Combine(dir, "zynth_license.json")) ||
                    (Directory.Exists(Path.Combine(dir, "mysql", "data")) && Directory.Exists(Path.Combine(dir, "htdocs", "zynth"))));
            }
            catch { return false; }
        }

        // null = the folder can be used, otherwise a sentence for the person
        public static string CheckFolder(string dir)
        {
            if (string.IsNullOrWhiteSpace(dir)) return "Please choose a folder.";
            string full;
            try
            {
                if (!Regex.IsMatch(dir, @"^[A-Za-z]:\\")) return "Please write the whole path, for example C:\\ZynthStack.";
                full = Path.GetFullPath(dir).TrimEnd('\\');
            }
            catch { return "This folder name does not work. Please choose another one."; }
            if (full.Length <= 2) return "Please choose a folder, not the whole drive.";
            if (IsLaunchpad(full)) return null;
            if (!Regex.IsMatch(full, @"^[A-Za-z]:[\\A-Za-z0-9._\-]+$")) return "Please use a folder without spaces or special letters, for example C:\\ZynthStack.";
            if (full.Length > 60) return "This path is too long. Please choose a shorter one.";
            string win = Environment.GetFolderPath(Environment.SpecialFolder.Windows), pf = Path.GetPathRoot(win) + "Program Files";
            if (full.StartsWith(win, StringComparison.OrdinalIgnoreCase) || full.StartsWith(pf, StringComparison.OrdinalIgnoreCase)) return "Windows protects this folder. Please choose another one, for example C:\\ZynthStack.";
            try
            {
                DriveInfo d = new DriveInfo(full.Substring(0, 1));
                if (!d.IsReady) return "This drive is not ready.";
                if (d.AvailableFreeSpace < 1500L * 1024 * 1024) return "There is not enough free space on this drive. Launchpad needs 1.5 GB.";
                if (Directory.Exists(full) && Directory.EnumerateFileSystemEntries(full).Any()) return "This folder already has other files in it. Please choose an empty or new folder.";
                bool isNew = !Directory.Exists(full);
                Directory.CreateDirectory(full);
                string t = Path.Combine(full, "write-test.tmp");
                File.WriteAllText(t, "x");
                File.Delete(t);
                if (isNew) Directory.Delete(full);
            }
            catch { return "Launchpad may not write into this folder. Please choose another one."; }
            return null;
        }

        public void Install(string targetDir)
        {
            targetDir = Path.GetFullPath(targetDir).TrimEnd('\\');
            bool isUpgrade = IsLaunchpad(targetDir);
            setAside.Clear();
            safetyCopy = null;
            databaseTouched = false;
            movedFrom = movedTo = 0;
            if (isUpgrade)
            {
                LoadExistingPortsIfPresent(targetDir);
                SetProgress(2, "Closing Launchpad");
                LogLine("Launchpad found in " + targetDir + ". Your websites, databases and settings stay.");
                StopOwnPrograms(targetDir);
                SetProgress(5, "Making a safety copy of your databases");
                CopyDatabases(targetDir);
            }
            Directory.CreateDirectory(targetDir);
            try
            {
                if (isUpgrade)
                {
                    SetProgress(9, "Removing the old program files");
                    SetOldProgramAside(targetDir);
                }
                InstallFiles(targetDir, isUpgrade);
            }
            catch
            {
                if (isUpgrade) Undo(targetDir);
                throw;
            }
            if (isUpgrade)
            {
                SetProgress(97, "Cleaning up");
                foreach (string o in Directory.GetDirectories(targetDir, "old-program-*")) { try { DeleteTree(o); } catch { LogLine("Some old files could not be deleted: " + o); } }
                LogLine("The old program files are gone. Your websites, databases, backups and settings are still there.");
            }
            if (Defender)
            {
                SetProgress(98, "Waiting for your answer to the Windows question");
                AddDefenderExclusion(targetDir);
            }
            if (Shortcuts)
            {
                SetProgress(99, "Creating shortcuts");
                CreateShortcuts(targetDir);
            }
            SetProgress(100, "Ready");
            LogLine("Finished.");
        }

        private void InstallFiles(string targetDir, bool isUpgrade)
        {
            SetProgress(10, "Unpacking");
            string tempZip = Path.Combine(Path.GetTempPath(), "zynth_payload_" + Guid.NewGuid().ToString("N") + ".zip");
            try
            {
                using (Stream res = Assembly.GetExecutingAssembly().GetManifestResourceStream("zynth_payload.zip"))
                {
                    if (res == null) throw new Exception("This installer is not complete. Please download it again.");
                    using (FileStream fs = new FileStream(tempZip, FileMode.Create, FileAccess.Write)) res.CopyTo(fs);
                }
                Unpack(tempZip, targetDir, isUpgrade);
                if (isUpgrade) BringBackOwnServerFiles(targetDir);
            }
            finally { try { File.Delete(tempZip); } catch { } }
            LogLine("All files are in place.");

            SetProgress(84, "Setting up the servers");
            ConfigureRuntimeFiles(targetDir, isUpgrade);
            LogLine("Web server port " + allocatedHttpPort + ", database port " + allocatedMysqlPort + ".");

            UTF8Encoding utf = new UTF8Encoding(false);
            string now = DateTime.UtcNow.ToString("o");
            File.WriteAllText(Path.Combine(targetDir, "zynth_version.json"), "{\r\n  \"version\": \"" + InstallerVersion + "\",\r\n  \"edition\": \"Launchpad\",\r\n  \"updated_at\": \"" + now + "\"\r\n}", utf);
            // not a key: the program only looks whether this file exists
            string mark = Path.Combine(targetDir, "zynth_license.json");
            if (!File.Exists(mark)) File.WriteAllText(mark, "{\r\n  \"edition\": \"Launchpad\",\r\n  \"installed_at\": \"" + now + "\"\r\n}", utf);
            WriteIntegrityManifest(targetDir);

            SetProgress(90, "Checking the servers");
            VerifyBinaries(targetDir);
            SetProgress(92, isUpgrade ? "Starting your databases" : "Starting the database");
            CheckDatabase(targetDir, isUpgrade);
        }

        // ---------- clean update: the old program goes, everything the person made stays ----------

        private readonly List<KeyValuePair<string, string>> setAside = new List<KeyValuePair<string, string>>();   // where it was, where it is now
        private string safetyCopy;
        private bool databaseTouched;
        private int movedFrom, movedTo;

        // Only this fixed list is the program. Whatever is not on it is never touched: websites in htdocs,
        // mysql\data, backups, saved themes and plugins, exports, settings, and folders we do not know.
        private static IEnumerable<string> ProgramParts(string root)
        {
            foreach (string d in new[] { "apache", "php", "scripts", "htdocs\\phpmyadmin", "htdocs\\zynth\\img" }) yield return d;
            string mysql = Path.Combine(root, "mysql"), app = Path.Combine(root, "htdocs", "zynth");
            if (Directory.Exists(mysql))
                foreach (string e in Directory.GetFileSystemEntries(mysql))
                    if (!Path.GetFileName(e).StartsWith("data", StringComparison.OrdinalIgnoreCase)) yield return "mysql\\" + Path.GetFileName(e);
            if (Directory.Exists(app))
                foreach (string f in new[] { "index.php", "prism.css", "favicon.ico" }) yield return "htdocs\\zynth\\" + f;
            foreach (string f in new[] { "ZynthStack.exe", "app.ico", "zynth_icon.ico", "zynth_logo.ico", "zynth_logo_v2.ico", "launch_hub.vbs", "open_foreground.vbs", "start_silent.vbs", "stop_silent.vbs", "Run_Zynth_Stack.bat", "Install_Zynth_Stack.bat", "setup_post_install.bat", "LICENSE.md", "NOTICE.md", "zynth_version.json", "integrity_manifest.json" }) yield return f;
        }

        private void SetOldProgramAside(string root)
        {
            string stamp = DateTime.Now.ToString("yyyyMMdd-HHmmss"), old = Path.Combine(root, "old-program-" + stamp), keep = Path.Combine(root, "backups", "settings-before-" + InstallerVersion + "-" + stamp);
            // settings somebody may have changed by hand
            foreach (string f in new[] { "php\\php.ini", "mysql\\my.ini", "mysql\\bin\\my.ini", "apache\\conf\\httpd.conf", "htdocs\\phpmyadmin\\config.inc.php", "config.json" })
            {
                string a = Path.Combine(root, f), b = Path.Combine(keep, f.Replace('\\', '_'));
                if (!File.Exists(a)) continue;
                Directory.CreateDirectory(keep);
                File.Copy(a, b, true);
            }
            foreach (string part in ProgramParts(root).ToList())
            {
                string from = Path.Combine(root, part), to = Path.Combine(old, part);
                if (!Directory.Exists(from) && !File.Exists(from)) continue;
                Directory.CreateDirectory(Path.GetDirectoryName(to));
                for (int attempt = 1; ; attempt++)
                {
                    try { if (Directory.Exists(from)) Directory.Move(from, to); else File.Move(from, to); break; }
                    catch (Exception ex)
                    {
                        if (!(ex is IOException) && !(ex is UnauthorizedAccessException)) throw;
                        if (attempt == 8) throw new Exception("Another program still uses this part of Launchpad: " + from + ". Please close it, or restart the PC, and try again.");
                        Thread.Sleep(600);
                    }
                }
                setAside.Add(new KeyValuePair<string, string>(from, to));
            }
            LogLine("The old program files are out of the way. Copies of its settings: " + keep);
        }

        // own certificates and server settings, and the list of ports of the websites
        private void BringBackOwnServerFiles(string root)
        {
            string conf = Path.Combine(root, "apache", "conf"), old = setAside.Where(p => p.Key.Equals(Path.Combine(root, "apache"), StringComparison.OrdinalIgnoreCase)).Select(p => Path.Combine(p.Value, "conf")).FirstOrDefault();
            if (old == null || !Directory.Exists(old)) return;
            foreach (string f in Directory.GetFiles(old, "*", SearchOption.AllDirectories))
            {
                string to = conf + f.Substring(old.Length);
                bool ports = Path.GetFileName(f).Equals("httpd-zynth-vhosts.conf", StringComparison.OrdinalIgnoreCase);
                if (File.Exists(to) && !ports) continue;
                Directory.CreateDirectory(Path.GetDirectoryName(to));
                File.Copy(f, to, true);
            }
        }

        // Puts everything back as it was before the update.
        private void Undo(string root)
        {
            LogLine("The update did not work. Everything goes back to how it was.");
            try { ZynthDb.Stop(root, 30); } catch { }
            if (movedTo > 0) ZynthDb.ChangePort(root, movedTo, movedFrom);
            string rep = Path.Combine(root, "mysql", "repair");
            if (Directory.Exists(rep) && !setAside.Any(p => p.Key.Equals(rep, StringComparison.OrdinalIgnoreCase))) { try { DeleteTree(rep); } catch { } }
            for (int i = setAside.Count - 1; i >= 0; i--)
            {
                KeyValuePair<string, string> p = setAside[i];
                try
                {
                    if (Directory.Exists(p.Key)) DeleteTree(p.Key); else if (File.Exists(p.Key)) File.Delete(p.Key);
                    if (Directory.Exists(p.Value)) Directory.Move(p.Value, p.Key); else File.Move(p.Value, p.Key);
                }
                catch (Exception ex) { LogLine("Could not put back " + p.Key + ": " + ex.Message + " It is in " + p.Value); }
            }
            try
            {
                foreach (string o in Directory.GetDirectories(root, "old-program-*"))
                    if (!Directory.EnumerateFiles(o, "*", SearchOption.AllDirectories).Any()) DeleteTree(o);
            }
            catch { }
            if (!databaseTouched || safetyCopy == null) return;
            string data = Path.Combine(root, "mysql", "data"), tried = Path.Combine(root, "mysql", "data-tried-" + DateTime.Now.ToString("yyyyMMdd-HHmmss"));
            try
            {
                Directory.Move(data, tried);
                CopyTree(safetyCopy, data);
                DeleteTree(tried);
                LogLine("Your databases are back from the safety copy.");
            }
            catch (Exception ex)
            {
                try { if (Directory.Exists(tried)) { if (Directory.Exists(data)) DeleteTree(data); Directory.Move(tried, data); } } catch { }
                LogLine("Your databases are in the safety copy: " + safetyCopy + " (" + ex.Message + ")");
            }
        }

        private static void CopyTree(string from, string to)
        {
            Directory.CreateDirectory(to);
            foreach (string d in Directory.GetDirectories(from, "*", SearchOption.AllDirectories)) Directory.CreateDirectory(to + d.Substring(from.Length));
            foreach (string f in Directory.GetFiles(from, "*", SearchOption.AllDirectories)) File.Copy(f, to + f.Substring(from.Length));
        }

        // Deletes a folder. A link inside it is removed, but never what it points to.
        private static void DeleteTree(string dir)
        {
            DirectoryInfo d = new DirectoryInfo(dir);
            if ((d.Attributes & FileAttributes.ReparsePoint) != 0) { Directory.Delete(dir, false); return; }
            foreach (DirectoryInfo s in d.GetDirectories()) DeleteTree(s.FullName);
            foreach (FileInfo f in d.GetFiles()) { if ((f.Attributes & FileAttributes.ReadOnly) != 0) f.Attributes = FileAttributes.Normal; f.Delete(); }
            if ((d.Attributes & FileAttributes.ReadOnly) != 0) d.Attributes = FileAttributes.Directory;
            for (int i = 0; ; i++) { try { Directory.Delete(dir, false); return; } catch (IOException) { if (i == 5) throw; Thread.Sleep(200); } }
        }

        private void Unpack(string zip, string targetDir, bool isUpgrade)
        {
            // An existing database folder is never mixed with files from the installer.
            string data = Path.Combine(targetDir, "mysql", "data");
            bool keepData = isUpgrade && Directory.Exists(Path.Combine(data, "mysql"));
            // Installers up to 2.6 left out one file, so on a new PC their database never started and holds no websites.
            if (keepData && !File.Exists(Path.Combine(data, "ib_logfile0")) &&
                Directory.GetDirectories(data).All(d => new[] { "mysql", "performance_schema", "sys", "phpmyadmin", "test" }.Contains(Path.GetFileName(d).ToLowerInvariant())))
            {
                databaseTouched = true;
                Directory.Delete(data, true);
                keepData = false;
                LogLine("The old database could not start and was empty. It gets a new one.");
            }
            string root = targetDir + "\\";
            Directory.CreateDirectory(root);
            using (ZipArchive archive = ZipFile.OpenRead(zip))
            {
                int total = archive.Entries.Count, count = 0;
                foreach (ZipArchiveEntry entry in archive.Entries)
                {
                    count++;
                    string norm = entry.FullName.Replace('/', '\\');
                    if (keepData && norm.StartsWith("mysql\\data\\", StringComparison.OrdinalIgnoreCase)) continue;
                    string dest = Path.GetFullPath(Path.Combine(targetDir, norm));
                    if (!dest.StartsWith(root, StringComparison.OrdinalIgnoreCase)) continue;
                    if (isUpgrade && KeepOnUpgrade(norm, dest)) continue;
                    if (string.IsNullOrEmpty(entry.Name)) { Directory.CreateDirectory(dest); continue; }
                    Directory.CreateDirectory(Path.GetDirectoryName(dest));
                    for (int attempt = 1; ; attempt++)
                    {
                        try { entry.ExtractToFile(dest, true); break; }
                        catch (IOException) { if (attempt == 5) throw; Thread.Sleep(700); }
                        catch (UnauthorizedAccessException) { if (attempt == 5) throw; Thread.Sleep(700); }
                    }
                    if (count % 60 == 0 || count == total) SetProgress(12 + (int)(count * 70L / Math.Max(1, total)), "Copying files");
                }
            }
        }

        private static bool KeepOnUpgrade(string norm, string dest)
        {
            if (!File.Exists(dest)) return false;
            if (norm.Equals("htdocs\\index.html", StringComparison.OrdinalIgnoreCase)) return true;   // it may be the start page of the person
            string n = Path.GetFileName(norm).ToLowerInvariant();
            return norm.StartsWith("htdocs\\zynth\\", StringComparison.OrdinalIgnoreCase) &&
                (n == "zynth_settings.json" || n == "backup_config.json" || n == "zynth_ports.json" || n == "zynth_daemons.json");
        }

        private static List<Process> OwnProcesses(string targetDir, string name)
        {
            int self = Process.GetCurrentProcess().Id;
            List<Process> own = new List<Process>();
            // by name first: the same installation can be open under a second folder name
            foreach (string n in name != null ? new[] { name } : new[] { "ZynthStack", "httpd", "mysqld", "php", "php-cgi", "mysqldump", "mysql", "pick_folder", "pick_zip" }) own.AddRange(ZynthDb.Own(targetDir, n));
            if (name == null)
                foreach (Process p in Process.GetProcesses())
                {
                    try { if (!own.Any(o => o.Id == p.Id) && p.MainModule.FileName.StartsWith(targetDir + "\\", StringComparison.OrdinalIgnoreCase)) own.Add(p); }
                    catch { }
                }
            return own.Where(p => p.Id != self).ToList();
        }

        private void StopOwnPrograms(string targetDir)
        {
            // The window first, so that it does not start the servers again.
            foreach (Process p in OwnProcesses(targetDir, "ZynthStack")) { try { p.Kill(); p.WaitForExit(4000); } catch { } }
            ZynthDb.Stop(targetDir, 90);
            foreach (Process p in OwnProcesses(targetDir, null)) { try { p.Kill(); p.WaitForExit(4000); } catch { } }
            if (OwnProcesses(targetDir, null).Count > 0) throw new Exception("Launchpad is still open. Please close it and try again. Nothing was changed.");
            LogLine("Launchpad is closed.");
        }

        private void CopyDatabases(string targetDir)
        {
            string data = Path.Combine(targetDir, "mysql", "data"), backups = Path.Combine(targetDir, "backups");
            if (!Directory.Exists(data)) return;
            FileInfo[] files = new DirectoryInfo(data).GetFiles("*", SearchOption.AllDirectories);
            long size = files.Sum(f => f.Length);
            if (new DriveInfo(targetDir.Substring(0, 1)).AvailableFreeSpace < 2 * size + 1800L * 1024 * 1024) throw new Exception("There is not enough free space for a safety copy of your databases. Please free some space and try again. Nothing was changed.");
            Directory.CreateDirectory(backups);
            string dest = Path.Combine(backups, "databases-before-" + InstallerVersion + "-" + DateTime.Now.ToString("yyyyMMdd-HHmmss"));
            foreach (string d in Directory.GetDirectories(data, "*", SearchOption.AllDirectories)) Directory.CreateDirectory(dest + d.Substring(data.Length));
            foreach (FileInfo f in files)
            {
                string to = dest + f.FullName.Substring(data.Length);
                Directory.CreateDirectory(Path.GetDirectoryName(to));
                f.CopyTo(to);
            }
            safetyCopy = dest;
            LogLine("Safety copy of your databases: " + dest);
            // only the two newest safety copies stay
            foreach (string o in Directory.GetDirectories(backups, "databases-before-*").OrderByDescending(d => Directory.GetCreationTimeUtc(d)).Skip(2)) { try { Directory.Delete(o, true); } catch { } }
        }

        // The installer only says "Ready" after the database really ran with its own settings.
        private void CheckDatabase(string root, bool isUpgrade)
        {
            databaseTouched = isUpgrade;
            ZynthDb.Result r = ZynthDb.Start(root, 600);
            if (!r.Ok && r.OldFormat)
            {
                LogLine("Your databases come from an older version and were not closed properly.");
                SetProgress(93, "Repairing your databases");
                string detail;
                if (!ZynthDb.RepairOldFiles(root, out detail)) throw new Exception("Your old databases could not be repaired. " + detail + " Nothing is lost: they are unchanged. Please write to support@zynthstack.com.");
                LogLine("Your databases are repaired.");
                r = ZynthDb.Start(root, 600);
            }
            if (r.OldPort > 0) { movedFrom = r.OldPort; movedTo = r.Port; LogLine("Another program uses port " + r.OldPort + ". The database uses port " + r.Port + " now."); }
            if (!r.Ok) throw new Exception(r.Message + (isUpgrade ? " Launchpad is as it was before the update. Your websites and databases are unchanged." : ""));
            allocatedMysqlPort = r.Port;
            LogLine("The database runs on port " + r.Port + ".");
            if (isUpgrade)
            {
                SetProgress(95, "Checking your databases");
                string answer = RunProcessWithTimeout(new ProcessStartInfo(Path.Combine(root, "mysql", "bin", "mariadb-upgrade.exe"), "--no-defaults -h 127.0.0.1 -P " + r.Port + " -u root") { UseShellExecute = false, CreateNoWindow = true }, 1800000, false);
                LogLine("Database check: " + (answer.IndexOf("error", StringComparison.OrdinalIgnoreCase) >= 0 || answer.StartsWith("Timed out") ? answer : "done"));
                if (!ZynthDb.Answers(r.Port)) throw new Exception("The database stopped during the check. Launchpad is as it was before the update. Your websites and databases are unchanged.");
            }
            ZynthDb.Result s = ZynthDb.Stop(root, 120);
            if (!s.Ok) throw new Exception(s.Message);
            ZynthDb.SetWanted(root, true);
            try { File.Delete(ZynthDb.StatusFile(root)); } catch { }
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

        private void ConfigureRuntimeFiles(string targetDir, bool isUpgrade)
        {
            string fwdPath = targetDir.Replace('\\', '/').TrimEnd('/');
            string bckPath = targetDir.Replace('/', '\\').TrimEnd('\\');

            // 1. Apache httpd.conf + extra/*.conf
            Directory.CreateDirectory(Path.Combine(targetDir, "apache", "logs"));
            Directory.CreateDirectory(Path.Combine(targetDir, "temp", "opcache_cache"));   // PHP stops Apache when this one is missing
            Directory.CreateDirectory(Path.Combine(targetDir, "backups"));

            string httpdConf = Path.Combine(targetDir, "apache", "conf", "httpd.conf");
            if (File.Exists(httpdConf))
            {
                string conf = File.ReadAllText(httpdConf, Encoding.UTF8);
                conf = Regex.Replace(conf, @"C:/Orion_Studio", fwdPath, RegexOptions.IgnoreCase);
                conf = Regex.Replace(conf, @"C:\\Orion_Studio", bckPath, RegexOptions.IgnoreCase);
                conf = Regex.Replace(conf, @"(?m)^Listen\s+(127\.0\.0\.1|\[::1\]):\d+", "Listen $1:" + allocatedHttpPort);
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
            string phpIni = Path.Combine(targetDir, "php", "php.ini");
            if (File.Exists(phpIni))
            {
                // its own cache name, so that two programs with the same PHP do not share one
                string id; using (MD5 md5 = MD5.Create()) id = BitConverter.ToString(md5.ComputeHash(Encoding.UTF8.GetBytes(targetDir.ToLowerInvariant()))).Replace("-", "").Substring(0, 12).ToLowerInvariant();
                string ini = Regex.Replace(File.ReadAllText(phpIni, Encoding.UTF8), @"(?m)^opcache\.cache_id.*\r?\n?", "");
                File.WriteAllText(phpIni, Regex.Replace(ini, @"(?m)^opcache\.enable\s*=", "opcache.cache_id = \"launchpad-" + id + "\"\r\nopcache.enable ="), new UTF8Encoding(false));
            }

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

            // phpMyAdmin must open our database, not the one of another program
            string pmaCfg = Path.Combine(targetDir, "htdocs", "phpmyadmin", "config.inc.php");
            if (File.Exists(pmaCfg))
                File.WriteAllText(pmaCfg, Regex.Replace(File.ReadAllText(pmaCfg, Encoding.UTF8), @"(\['port'\]\s*=\s*')\d*'", "${1}" + allocatedMysqlPort + "'"), new UTF8Encoding(false));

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
            string cfgFile = Path.Combine(targetDir, "config.json"), had = isUpgrade && File.Exists(cfgFile) ? File.ReadAllText(cfgFile, Encoding.UTF8) : "";
            if (had.Contains("\"HubUrl\"") && had.Contains("\"HttpPort\"") && had.Contains("\"MysqlPort\"")) return;   // same ports, and other settings in it stay
            string cfgJson = string.Format("{{\r\n  \"HubUrl\": \"{0}\",\r\n  \"HttpPort\": {1},\r\n  \"MysqlPort\": {2}\r\n}}", hubUrl, allocatedHttpPort, allocatedMysqlPort);
            File.WriteAllText(Path.Combine(targetDir, "config.json"), cfgJson, new UTF8Encoding(false));
        }

        private string RunProcessWithTimeout(ProcessStartInfo psi, int timeoutMs, bool readStderr)
        {
            // without these two, reading the output below throws and leaves the helper database running
            psi.RedirectStandardOutput = true;
            psi.RedirectStandardError = true;
            using (Process p = Process.Start(psi))
            {
                if (p == null) return "";
                StringBuilder sb = new StringBuilder();
                if (readStderr)
                    p.ErrorDataReceived += (s, e) => { if (e.Data != null && sb.Length < 1024) sb.AppendLine(e.Data); };
                else
                    p.OutputDataReceived += (s, e) => { if (e.Data != null && sb.Length < 1024) sb.AppendLine(e.Data); };

                p.BeginErrorReadLine();
                p.BeginOutputReadLine();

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

    // The window. Colours, shapes and words follow zynthstack.com.
    public class SetupWindow
    {
        public readonly Window Window;
        public readonly Engine Engine = new Engine();
        private readonly bool update;
        private bool working;
        private int step;
        private const string TERMS = "You may install Launchpad on your Windows computers and use it for free to build, test and manage websites. The websites, databases, themes, plugins and backups you make belong to you.\n\n" +
            "#Please do not\nGive changed copies of Launchpad to other people. Remove its licence or safety checks. Open it to the internet: it is made for your own computer, and its standard logins are not safe for a public website.\n\n" +
            "#The safety check\nLaunchpad checks whether its own files were changed or damaged. If they were, it may refuse to start. Install it again to repair it.\n\n" +
            "#Programs from others\nThe installer brings Apache, PHP, MariaDB, phpMyAdmin, WP-CLI and WordPress. Each of them has its own licence.\n\n" +
            "#No guarantee\nLaunchpad is free and comes as it is, without any guarantee. As far as the law allows, ZynthStack is not liable for damage from using it. Make a backup of your projects before you update or try something big.\n\n" +
            "#Privacy\nYour websites, databases, files and passwords stay on your computer.\n\nQuestions? support@zynthstack.com";

        private const string XAML = @"
<Window xmlns='http://schemas.microsoft.com/winfx/2006/xaml/presentation' xmlns:x='http://schemas.microsoft.com/winfx/2006/xaml'
  Title='ZynthStack Launchpad Setup' Width='900' Height='640' WindowStyle='None' AllowsTransparency='True' Background='Transparent' ResizeMode='CanMinimize'
  WindowStartupLocation='CenterScreen' FontFamily='Segoe UI Variable Display, Segoe UI' FontSize='15' Foreground='#161233' TextOptions.TextFormattingMode='Ideal' UseLayoutRounding='True'>
 <Window.Resources>
  <Style x:Key='Ring'><Setter Property='Control.Template'><Setter.Value><ControlTemplate><Border CornerRadius='26' BorderBrush='#6C4BFF' BorderThickness='2.5' Margin='-4'/></ControlTemplate></Setter.Value></Setter></Style>
  <Style x:Key='Main' TargetType='Button'>
   <Setter Property='Foreground' Value='White'/><Setter Property='FontWeight' Value='SemiBold'/><Setter Property='Cursor' Value='Hand'/><Setter Property='FocusVisualStyle' Value='{StaticResource Ring}'/>
   <Setter Property='Background'><Setter.Value><LinearGradientBrush StartPoint='0,0' EndPoint='1,1'><GradientStop Color='#6C4BFF'/><GradientStop Color='#7D5CFF' Offset='1'/></LinearGradientBrush></Setter.Value></Setter>
   <Setter Property='Template'><Setter.Value><ControlTemplate TargetType='Button'>
     <Border x:Name='b' CornerRadius='23' Background='{TemplateBinding Background}' Padding='28,11,28,13' RenderTransformOrigin='.5,.5'>
      <Border.RenderTransform><ScaleTransform x:Name='s'/></Border.RenderTransform>
      <Border.Effect><DropShadowEffect Color='#6C4BFF' BlurRadius='22' ShadowDepth='8' Direction='270' Opacity='.35'/></Border.Effect>
      <ContentPresenter HorizontalAlignment='Center' VerticalAlignment='Center'/></Border>
     <ControlTemplate.Triggers>
      <Trigger Property='IsMouseOver' Value='True'><Setter TargetName='b' Property='Background' Value='#5A3BF0'/></Trigger>
      <Trigger Property='IsPressed' Value='True'><Setter TargetName='b' Property='RenderTransform'><Setter.Value><ScaleTransform ScaleX='.97' ScaleY='.97'/></Setter.Value></Setter></Trigger>
      <Trigger Property='IsEnabled' Value='False'><Setter TargetName='b' Property='Background' Value='#CFC8EE'/><Setter TargetName='b' Property='Effect' Value='{x:Null}'/><Setter Property='Foreground' Value='#5A557A'/></Trigger>
     </ControlTemplate.Triggers></ControlTemplate></Setter.Value></Setter>
  </Style>
  <Style x:Key='Quiet' TargetType='Button'>
   <Setter Property='Foreground' Value='#161233'/><Setter Property='FontWeight' Value='SemiBold'/><Setter Property='Cursor' Value='Hand'/><Setter Property='FocusVisualStyle' Value='{StaticResource Ring}'/>
   <Setter Property='Template'><Setter.Value><ControlTemplate TargetType='Button'>
     <Border x:Name='b' CornerRadius='23' Background='White' BorderBrush='#22161233' BorderThickness='1' Padding='22,10,22,12'><ContentPresenter HorizontalAlignment='Center' VerticalAlignment='Center'/></Border>
     <ControlTemplate.Triggers><Trigger Property='IsMouseOver' Value='True'><Setter TargetName='b' Property='Background' Value='#F1EDFF'/><Setter TargetName='b' Property='BorderBrush' Value='#6C4BFF'/></Trigger></ControlTemplate.Triggers></ControlTemplate></Setter.Value></Setter>
  </Style>
  <Style x:Key='Bar' TargetType='Button'>
   <Setter Property='Width' Value='40'/><Setter Property='Height' Value='36'/><Setter Property='Foreground' Value='#5A557A'/><Setter Property='FontFamily' Value='Segoe MDL2 Assets'/><Setter Property='FontSize' Value='11'/><Setter Property='FocusVisualStyle' Value='{StaticResource Ring}'/>
   <Setter Property='Template'><Setter.Value><ControlTemplate TargetType='Button'><Border x:Name='b' CornerRadius='12' Background='Transparent'><ContentPresenter HorizontalAlignment='Center' VerticalAlignment='Center'/></Border>
     <ControlTemplate.Triggers><Trigger Property='IsMouseOver' Value='True'><Setter TargetName='b' Property='Background' Value='#1F6C4BFF'/></Trigger></ControlTemplate.Triggers></ControlTemplate></Setter.Value></Setter>
  </Style>
  <Style TargetType='CheckBox'>
   <Setter Property='Cursor' Value='Hand'/><Setter Property='Foreground' Value='#161233'/>
   <Setter Property='Template'><Setter.Value><ControlTemplate TargetType='CheckBox'>
     <DockPanel Background='Transparent'><Border x:Name='box' DockPanel.Dock='Left' Width='24' Height='24' CornerRadius='8' Background='White' BorderBrush='#8B84B0' BorderThickness='1.5' VerticalAlignment='Top' Margin='0,0,12,0'>
       <Path x:Name='tick' Data='M5,11 L9.5,15 L16,6.5' Stroke='White' StrokeThickness='2.6' StrokeStartLineCap='Round' StrokeEndLineCap='Round' StrokeLineJoin='Round' Visibility='Hidden'/></Border>
       <ContentPresenter VerticalAlignment='Center'/></DockPanel>
     <ControlTemplate.Triggers><Trigger Property='IsChecked' Value='True'><Setter TargetName='box' Property='Background' Value='#6C4BFF'/><Setter TargetName='box' Property='BorderBrush' Value='#6C4BFF'/><Setter TargetName='tick' Property='Visibility' Value='Visible'/></Trigger>
       <Trigger Property='IsKeyboardFocused' Value='True'><Setter TargetName='box' Property='BorderBrush' Value='#161233'/><Setter TargetName='box' Property='BorderThickness' Value='2.5'/></Trigger></ControlTemplate.Triggers></ControlTemplate></Setter.Value></Setter>
  </Style>
  <Style TargetType='ScrollBar'><Setter Property='Width' Value='8'/><Setter Property='Template'><Setter.Value><ControlTemplate TargetType='ScrollBar'><Border CornerRadius='4' Background='#146C4BFF'><Track x:Name='PART_Track' IsDirectionReversed='True'><Track.Thumb><Thumb><Thumb.Template><ControlTemplate TargetType='Thumb'><Border CornerRadius='4' Background='#9A86F5'/></ControlTemplate></Thumb.Template></Thumb></Track.Thumb></Track></Border></ControlTemplate></Setter.Value></Setter></Style>
  <Style x:Key='H' TargetType='TextBlock'><Setter Property='FontSize' Value='34'/><Setter Property='FontWeight' Value='Bold'/><Setter Property='TextWrapping' Value='Wrap'/></Style>
  <Style x:Key='P' TargetType='TextBlock'><Setter Property='Foreground' Value='#5A557A'/><Setter Property='FontSize' Value='16'/><Setter Property='TextWrapping' Value='Wrap'/><Setter Property='LineHeight' Value='24'/><Setter Property='Margin' Value='0,8,0,0'/></Style>
  <Style x:Key='Card' TargetType='Border'><Setter Property='Background' Value='White'/><Setter Property='CornerRadius' Value='24'/><Setter Property='Padding' Value='26,22'/>
   <Setter Property='Effect'><Setter.Value><DropShadowEffect Color='#161233' BlurRadius='36' ShadowDepth='12' Direction='270' Opacity='.1'/></Setter.Value></Setter></Style>
 </Window.Resources>
 <Border Margin='22' CornerRadius='30' Background='#F7F5FF'>
  <Border.Effect><DropShadowEffect Color='#161233' BlurRadius='22' ShadowDepth='5' Direction='270' Opacity='.3'/></Border.Effect>
  <Grid>
   <Border CornerRadius='30'><Border.Background><RadialGradientBrush Center='.16,.12' GradientOrigin='.16,.12' RadiusX='.55' RadiusY='.6'><GradientStop Color='#3A6C4BFF'/><GradientStop Color='#006C4BFF' Offset='1'/></RadialGradientBrush></Border.Background></Border>
   <Border CornerRadius='30'><Border.Background><RadialGradientBrush Center='.92,.2' GradientOrigin='.92,.2' RadiusX='.5' RadiusY='.6'><GradientStop Color='#33FF5C7A'/><GradientStop Color='#00FF5C7A' Offset='1'/></RadialGradientBrush></Border.Background></Border>
   <Border CornerRadius='30'><Border.Background><RadialGradientBrush Center='.6,1' GradientOrigin='.6,1' RadiusX='.6' RadiusY='.5'><GradientStop Color='#3819D3A2'/><GradientStop Color='#0019D3A2' Offset='1'/></RadialGradientBrush></Border.Background></Border>
   <Grid Margin='34,20,34,28'>
    <Grid.RowDefinitions><RowDefinition Height='44'/><RowDefinition/><RowDefinition Height='Auto'/></Grid.RowDefinitions>
    <Grid x:Name='drag' Background='#01FFFFFF'>
     <StackPanel Orientation='Horizontal' VerticalAlignment='Center'><Viewbox Width='34' Height='34'><Grid Width='64' Height='64'><Ellipse><Ellipse.Fill><LinearGradientBrush StartPoint='0,0' EndPoint='1,1'><GradientStop Color='#6C4BFF'/><GradientStop Color='#FF5C7A' Offset='.55'/><GradientStop Color='#FFC933' Offset='1'/></LinearGradientBrush></Ellipse.Fill></Ellipse><Path Fill='White' Data='M18 19h28v7L28 39h18v6H18v-7l18-13H18z'/></Grid></Viewbox>
      <TextBlock Text='ZynthStack Launchpad' FontWeight='Bold' FontSize='16' Margin='12,0,0,2' VerticalAlignment='Center'/></StackPanel>
     <StackPanel x:Name='dots' Orientation='Horizontal' HorizontalAlignment='Right' VerticalAlignment='Center' Margin='0,0,104,0'/>
     <StackPanel Orientation='Horizontal' HorizontalAlignment='Right' VerticalAlignment='Center'><Button x:Name='min' Style='{StaticResource Bar}' Content='&#xE921;' AutomationProperties.Name='Minimise' IsTabStop='False'/><Button x:Name='close' Style='{StaticResource Bar}' Content='&#xE8BB;' AutomationProperties.Name='Close' IsTabStop='False'/></StackPanel>
    </Grid>
    <Grid Grid.Row='1' Margin='0,18,0,18'>
     <Grid x:Name='p0'><Grid.ColumnDefinitions><ColumnDefinition/><ColumnDefinition Width='300'/></Grid.ColumnDefinitions>
      <StackPanel VerticalAlignment='Center' Margin='0,0,34,0'>
       <TextBlock Style='{StaticResource H}' FontSize='42' LineHeight='46' LineStackingStrategy='BlockLineHeight' Text='Your own website studio.'/>
       <TextBlock Style='{StaticResource P}' FontSize='17' LineHeight='26' Margin='0,16,0,0' Text='Launchpad builds and runs WordPress websites on this PC. Everything it needs is inside. It is free, and you need no account.'/></StackPanel>
      <Border Grid.Column='1' Style='{StaticResource Card}' VerticalAlignment='Center'><StackPanel><TextBlock Text='Your PC' FontWeight='Bold' FontSize='18' Margin='0,0,0,6'/><StackPanel x:Name='checks'/></StackPanel></Border>
     </Grid>
     <DockPanel x:Name='p1' Visibility='Collapsed'>
      <TextBlock DockPanel.Dock='Top' Style='{StaticResource H}' Text='The rules, in plain words.'/>
      <CheckBox x:Name='accept' DockPanel.Dock='Bottom' Margin='4,16,0,0' HorizontalAlignment='Left'><TextBlock Text='I have read this and I agree.' FontWeight='SemiBold' FontSize='16'/></CheckBox>
      <Border Style='{StaticResource Card}' Margin='0,16,0,0' Padding='26,18,10,18'><ScrollViewer VerticalScrollBarVisibility='Auto'><TextBlock x:Name='terms' TextWrapping='Wrap' LineHeight='23' Foreground='#5A557A' Margin='0,0,18,0'/></ScrollViewer></Border>
     </DockPanel>
     <StackPanel x:Name='p2' Visibility='Collapsed' VerticalAlignment='Center'>
      <TextBlock x:Name='whereTitle' Style='{StaticResource H}' Text='Where should it live?'/>
      <TextBlock x:Name='whereText' Style='{StaticResource P}' Text='This folder is a good choice. Your websites are saved in it too.'/>
      <Border Style='{StaticResource Card}' Margin='0,20,0,0'><StackPanel>
       <Grid><Grid.ColumnDefinitions><ColumnDefinition/><ColumnDefinition Width='Auto'/></Grid.ColumnDefinitions>
        <Border x:Name='dirBox' CornerRadius='16' Background='#F7F5FF' BorderBrush='#8B84B0' BorderThickness='1'><TextBox x:Name='dir' AutomationProperties.Name='Folder' Text='C:\ZynthStack' FontSize='17' Background='Transparent' BorderThickness='0' Padding='14,11' VerticalContentAlignment='Center'/></Border>
        <Button x:Name='browse' Grid.Column='1' Style='{StaticResource Quiet}' Content='Choose…' Margin='12,0,0,0'/></Grid>
       <TextBlock x:Name='dirMsg' TextWrapping='Wrap' Margin='4,10,0,0' Foreground='#B3203F' FontWeight='SemiBold' Visibility='Collapsed'/>
       <CheckBox x:Name='links' Margin='4,20,0,0' IsChecked='True'><TextBlock Text='Put Launchpad on the desktop and in the Start menu'/></CheckBox>
       <CheckBox x:Name='def' Margin='4,14,0,0'><StackPanel><TextBlock Text='Faster websites: Windows Defender skips this folder'/><TextBlock Text='Optional. Windows asks for permission, and viruses in this folder are then not found.' Foreground='#5A557A' FontSize='13.5' TextWrapping='Wrap' Margin='0,2,0,0'/></StackPanel></CheckBox>
      </StackPanel></Border>
     </StackPanel>
     <StackPanel x:Name='p3' Visibility='Collapsed' VerticalAlignment='Center' HorizontalAlignment='Center' Width='640'>
      <Viewbox x:Name='bigZ' Width='150' Height='150'><Canvas Width='120' Height='120'>
       <Path Data='M28,30 H92' Stroke='#226C4BFF' StrokeThickness='20' StrokeStartLineCap='Round' StrokeEndLineCap='Round'/><Path Data='M88,42 L32,80' Stroke='#22FF5C7A' StrokeThickness='20' StrokeStartLineCap='Round' StrokeEndLineCap='Round'/><Path Data='M28,92 H92' Stroke='#2219D3A2' StrokeThickness='20' StrokeStartLineCap='Round' StrokeEndLineCap='Round'/>
       <Line x:Name='z0' X1='28' Y1='30' X2='28' Y2='30' Stroke='#6C4BFF' StrokeThickness='20' StrokeStartLineCap='Round' StrokeEndLineCap='Round' Visibility='Hidden'/><Line x:Name='z1' X1='88' Y1='42' X2='88' Y2='42' Stroke='#FF5C7A' StrokeThickness='20' StrokeStartLineCap='Round' StrokeEndLineCap='Round' Visibility='Hidden'/><Line x:Name='z2' X1='28' Y1='92' X2='28' Y2='92' Stroke='#19D3A2' StrokeThickness='20' StrokeStartLineCap='Round' StrokeEndLineCap='Round' Visibility='Hidden'/></Canvas></Viewbox>
      <TextBlock x:Name='doing' Style='{StaticResource H}' TextAlignment='Center' Margin='0,18,0,0' Text='Installing'/>
      <TextBlock x:Name='doingText' Style='{StaticResource P}' TextAlignment='Center' Text='Starting' AutomationProperties.LiveSetting='Polite'/>
      <Border x:Name='logCard' Style='{StaticResource Card}' Padding='18,12' Margin='0,16,0,0' Height='120' Visibility='Collapsed'><TextBox x:Name='log' AutomationProperties.Name='Details' IsReadOnly='True' TextWrapping='Wrap' BorderThickness='0' Background='Transparent' Foreground='#5A557A' FontSize='13' VerticalScrollBarVisibility='Auto'/></Border>
     </StackPanel>
    </Grid>
    <DockPanel Grid.Row='2' LastChildFill='False'><Button x:Name='back' Style='{StaticResource Quiet}' Content='Back' Visibility='Hidden'/><Button x:Name='details' Style='{StaticResource Quiet}' Content='Details' Visibility='Collapsed'/><Button x:Name='next' DockPanel.Dock='Right' Style='{StaticResource Main}' Content='Next' IsDefault='True'/></DockPanel>
   </Grid></Grid></Border>
</Window>";

        private T Get<T>(string n) where T : class { return (T)Window.FindName(n); }
        private Button Next { get { return Get<Button>("next"); } }

        public SetupWindow(string upgradePath)
        {
            Window = (Window)XamlReader.Parse(XAML);
            update = !string.IsNullOrWhiteSpace(upgradePath) && Engine.IsLaunchpad(upgradePath);
            try { Window.Icon = System.Windows.Interop.Imaging.CreateBitmapSourceFromHIcon(System.Drawing.Icon.ExtractAssociatedIcon(Assembly.GetExecutingAssembly().Location).Handle, Int32Rect.Empty, BitmapSizeOptions.FromEmptyOptions()); } catch { }
            // small or strongly enlarged screens
            Rect area = SystemParameters.WorkArea;
            double fit = Math.Min(1, Math.Min(area.Width / Window.Width, area.Height / Window.Height));
            if (fit < 1) { ((FrameworkElement)Window.Content).LayoutTransform = new ScaleTransform(fit, fit); Window.Width *= fit; Window.Height *= fit; }

            Get<Grid>("drag").MouseLeftButtonDown += (s, e) => { try { Window.DragMove(); } catch { } };
            Get<Button>("min").Click += (s, e) => Window.WindowState = WindowState.Minimized;
            Get<Button>("close").Click += (s, e) => Window.Close();
            Window.Closing += (s, e) => { if (working) e.Cancel = true; };
            Get<Button>("back").Click += (s, e) => Show(step - 1);
            Next.Click += (s, e) => Forward();
            Get<CheckBox>("accept").Click += (s, e) => Next.IsEnabled = Get<CheckBox>("accept").IsChecked == true;
            TextBox dir = Get<TextBox>("dir");
            dir.TextChanged += (s, e) => { Message(null); NameButton(); };
            Get<Button>("browse").Click += (s, e) => Browse(dir);
            Get<Button>("details").Click += (s, e) => { Border c = Get<Border>("logCard"); bool open = c.Visibility != Visibility.Visible; c.Visibility = open ? Visibility.Visible : Visibility.Collapsed; Get<Viewbox>("bigZ").Height = open ? 90 : 150; };

            foreach (string part in TERMS.Split('\n'))
            {
                TextBlock t = Get<TextBlock>("terms");
                if (part.StartsWith("#")) t.Inlines.Add(new Run(part.Substring(1)) { FontWeight = FontWeights.Bold, Foreground = Ink });
                else t.Inlines.Add(new Run(part));
                t.Inlines.Add(new LineBreak());
            }
            if (update)
            {
                dir.Text = upgradePath.TrimEnd('\\');
                dir.IsReadOnly = true;
                Get<Button>("browse").Visibility = Visibility.Collapsed;
                Get<TextBlock>("whereTitle").Text = "Launchpad " + Engine.InstallerVersion + " is ready.";
                Get<TextBlock>("whereText").Text = "The old program files are removed and fresh ones go in. Your websites, databases, backups and settings stay. A safety copy of your databases is made first.";
            }
            string found = update ? null : Engine.FindLaunchpad();
            if (found != null)
            {
                dir.Text = found;
                Get<TextBlock>("whereTitle").Text = "You already have Launchpad.";
                Get<TextBlock>("whereText").Text = "The old program files are removed and fresh ones go in. Your websites, databases, backups and settings stay. A safety copy of your databases is made first.";
            }
            CheckPc();
            Show(update ? 2 : 0);
        }

        private static readonly Brush Ink = new SolidColorBrush(Color.FromRgb(22, 18, 51));

        private void CheckPc()
        {
            Engine.ChoosePorts();
            bool x64 = Environment.Is64BitOperatingSystem;
            Row(x64, x64 ? "64-bit Windows" : "Launchpad needs 64-bit Windows");
            double gb = 0;
            try { gb = new DriveInfo(Path.GetPathRoot(Environment.SystemDirectory)).AvailableFreeSpace / 1073741824.0; } catch { }
            Row(gb > 1.5, gb > 1.5 ? string.Format("{0:N0} GB free space", Math.Floor(gb)) : "Only a little free space");
            Row(true, Engine.allocatedHttpPort == 80 && Engine.allocatedMysqlPort == 3306 ? "Ports are free" : "Another server runs. Launchpad uses its own ports.");
            Row(true, "Web server, PHP and database are included");
        }

        private void Row(bool ok, string text)
        {
            Grid g = new Grid { Margin = new Thickness(0, 10, 0, 0) };
            g.ColumnDefinitions.Add(new ColumnDefinition { Width = GridLength.Auto });
            g.ColumnDefinitions.Add(new ColumnDefinition());
            Border dot = new Border { Width = 24, Height = 24, CornerRadius = new CornerRadius(12), VerticalAlignment = VerticalAlignment.Top, Background = new SolidColorBrush(ok ? Color.FromRgb(11, 143, 107) : Color.FromRgb(217, 47, 85)) };
            dot.Child = new System.Windows.Shapes.Path { Data = Geometry.Parse(ok ? "M7,12.5 L10.7,16 L17,8.5" : "M12,6.5 V13 M12,17 V17.2"), Stroke = Brushes.White, StrokeThickness = 2.4, StrokeStartLineCap = PenLineCap.Round, StrokeEndLineCap = PenLineCap.Round };
            TextBlock t = new TextBlock { Text = text, TextWrapping = TextWrapping.Wrap, Margin = new Thickness(12, 1, 0, 0) };
            Grid.SetColumn(t, 1);
            g.Children.Add(dot);
            g.Children.Add(t);
            Get<StackPanel>("checks").Children.Add(g);
        }

        private void Browse(TextBox dir)
        {
            using (System.Windows.Forms.FolderBrowserDialog d = new System.Windows.Forms.FolderBrowserDialog())
            {
                d.Description = "Choose the folder for Launchpad";
                if (d.ShowDialog() != System.Windows.Forms.DialogResult.OK) return;
                string sel = d.SelectedPath.TrimEnd('\\');
                dir.Text = Engine.IsLaunchpad(sel) || sel.EndsWith("ZynthStack", StringComparison.OrdinalIgnoreCase) ? sel : sel + "\\ZynthStack";
            }
        }

        private void Message(string m)
        {
            TextBlock t = Get<TextBlock>("dirMsg");
            t.Text = m ?? "";
            t.Visibility = m == null ? Visibility.Collapsed : Visibility.Visible;
        }

        private void NameButton() { if (step == 2) Next.Content = Engine.IsLaunchpad(Get<TextBox>("dir").Text.Trim()) ? "Update now" : "Install now"; }

        public void Show(int n)
        {
            step = n;
            for (int i = 0; i < 4; i++) Get<FrameworkElement>("p" + i).Visibility = i == n ? Visibility.Visible : Visibility.Collapsed;
            StackPanel dots = Get<StackPanel>("dots");
            dots.Children.Clear();
            string[] names = { "Welcome", "Rules", "Folder", update ? "Update" : "Install" };
            for (int i = 0; i < 4; i++)
            {
                bool now = i == n;
                Border b = new Border { CornerRadius = new CornerRadius(13), Height = 26, MinWidth = 26, Margin = new Thickness(6, 0, 0, 0), Background = new SolidColorBrush(now ? Color.FromRgb(108, 75, 255) : i < n ? Color.FromRgb(214, 205, 255) : Color.FromArgb(170, 255, 255, 255)) };
                b.Child = new TextBlock { Text = now ? (i + 1) + "  " + names[i] : (i + 1).ToString(), FontSize = 13, FontWeight = FontWeights.SemiBold, Margin = new Thickness(now ? 12 : 0, 0, now ? 12 : 0, 1), HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center, Foreground = now ? Brushes.White : Ink };
                dots.Children.Add(b);
            }
            Get<Button>("back").Visibility = n == 1 || (n == 2 && !update) ? Visibility.Visible : Visibility.Hidden;
            Next.IsEnabled = n == 0 ? Environment.Is64BitOperatingSystem : n != 1 || Get<CheckBox>("accept").IsChecked == true;
            Next.Content = "Next";
            NameButton();
            FrameworkElement page = Get<FrameworkElement>("p" + n);
            if (SystemParameters.ClientAreaAnimation)
            {
                TranslateTransform move = new TranslateTransform();
                page.RenderTransform = move;
                IEasingFunction ease = new QuinticEase { EasingMode = EasingMode.EaseOut };
                move.BeginAnimation(TranslateTransform.XProperty, new DoubleAnimation(46, 0, TimeSpan.FromMilliseconds(520)) { EasingFunction = ease });
                page.BeginAnimation(UIElement.OpacityProperty, new DoubleAnimation(0, 1, TimeSpan.FromMilliseconds(260)));
            }
        }

        private async void Forward()
        {
            if (step < 2) { Show(step + 1); return; }
            if (step == 3)
            {
                string exe = Path.Combine(Get<TextBox>("dir").Text.Trim(), "ZynthStack.exe");
                if ((string)Next.Content == "Open Launchpad") { try { Process.Start(new ProcessStartInfo(exe) { WorkingDirectory = Path.GetDirectoryName(exe), UseShellExecute = true }); } catch { } Window.Close(); }
                else Show(2);
                return;
            }
            string target = Get<TextBox>("dir").Text.Trim().TrimEnd('\\'), problem = Engine.CheckFolder(target);
            if (problem != null) { Message(problem); return; }
            await Work(target);
        }

        public async Task Work(string target)
        {
            bool old = Engine.IsLaunchpad(target);
            Engine.Shortcuts = Get<CheckBox>("links").IsChecked == true;
            Engine.Defender = Get<CheckBox>("def").IsChecked == true;
            Engine.OnProgress = (p, t) => Window.Dispatcher.BeginInvoke((Action)(() => Progress(p, t)));
            Engine.OnLog = m => Window.Dispatcher.BeginInvoke((Action)(() => Get<TextBox>("log").AppendText(m + "\r\n")));
            Show(3);
            Get<TextBlock>("doing").Text = old ? "Updating" : "Installing";
            Next.Visibility = Visibility.Hidden;
            Get<Button>("back").Visibility = Visibility.Collapsed;
            Get<Button>("details").Visibility = Visibility.Visible;
            Progress(0, "Starting");
            working = true;
            string error = null;
            try { await Task.Run(() => Engine.Install(target)); }
            catch (Exception ex) { error = ex.Message; }
            working = false;
            Next.Visibility = Visibility.Visible;
            if (error == null)
            {
                Get<TextBlock>("doing").Text = old ? "Updated." : "Ready.";
                Get<TextBlock>("doingText").Text = old ? "Everything you made is still there. You can open Launchpad now." : "Open Launchpad and make your first website.";
                Next.Content = "Open Launchpad";
            }
            else
            {
                Get<TextBlock>("doing").Text = "That did not work.";
                Get<TextBlock>("doingText").Text = error;
                Get<TextBox>("log").AppendText(error + "\r\n");
                Next.Content = "Try again";
            }
            Next.Focus();
        }

        public void Progress(int pct, string text)
        {
            Get<TextBlock>("doingText").Text = pct >= 100 ? text : text + "  ·  " + pct + "%";
            double[,] ends = { { 28, 30, 92, 30 }, { 88, 42, 32, 80 }, { 28, 92, 92, 92 } };
            for (int i = 0; i < 3; i++)
            {
                double part = Math.Max(0, Math.Min(1, pct / 100.0 * 3 - i));
                Line z = Get<Line>("z" + i);
                z.Visibility = part > 0 ? Visibility.Visible : Visibility.Hidden;
                TimeSpan d = TimeSpan.FromMilliseconds(SystemParameters.ClientAreaAnimation ? 400 : 0);
                z.BeginAnimation(Line.X2Property, new DoubleAnimation(ends[i, 0] + (ends[i, 2] - ends[i, 0]) * part, d));
                z.BeginAnimation(Line.Y2Property, new DoubleAnimation(ends[i, 1] + (ends[i, 3] - ends[i, 1]) * part, d));
            }
        }
    }
}