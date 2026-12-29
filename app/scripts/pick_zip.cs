using System;
using System.IO;
using System.Windows.Forms;

namespace ZynthFilePicker
{
    public class Program
    {
        [STAThread]
        public static void Main(string[] args)
        {
            try
            {
                OpenFileDialog ofd = new OpenFileDialog();
                ofd.Title = (args.Length > 0 && !string.IsNullOrEmpty(args[0])) ? args[0] : "ZynthStack Launchpad - Select Theme or Plugin (.zip)";
                ofd.Filter = "WordPress Packages (*.zip)|*.zip|All Archives (*.zip;*.tar;*.gz)|*.zip;*.tar;*.gz|All Files (*.*)|*.*";
                ofd.FilterIndex = 1;
                ofd.RestoreDirectory = true;
                ofd.CheckFileExists = true;
                ofd.CheckPathExists = true;

                if (args.Length > 1 && Directory.Exists(args[1]))
                {
                    ofd.InitialDirectory = args[1];
                }
                else
                {
                    string downloads = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.UserProfile), "Downloads");
                    if (Directory.Exists(downloads))
                        ofd.InitialDirectory = downloads;
                }

                if (ofd.ShowDialog() == DialogResult.OK)
                {
                    Console.Write(ofd.FileName);
                    Environment.Exit(0);
                }
                else
                {
                    Environment.Exit(1);
                }
            }
            catch (Exception ex)
            {
                Console.Error.WriteLine(ex.Message);
                Environment.Exit(2);
            }
        }
    }
}
