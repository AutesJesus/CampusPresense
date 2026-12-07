// Campus Presense Staff: the admin / security / DRRM portal in its own Windows app.
// A window around Microsoft Edge WebView2 (built into Windows 10/11) that opens the staff portal, keeps
// staff inside the campus site (other links open in the normal browser) and falls back to the Offline
// Scanner when there's no internet. One .exe does everything; what it does depends on its file name:
//   "...Setup.exe"    → installs for this Windows user (Start menu + desktop shortcuts, uninstall entry)
//   "...Portable.exe" → runs from anywhere and keeps its data in a folder next to itself
//   anything else     → the installed app (data in %LOCALAPPDATA%\CampusPresenseStaff)
// The WebView2 library files are packed inside the .exe and unpacked on first run.
// Built with the C# compiler that ships with Windows (.NET Framework 4.8): see build.ps1.
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Threading;
using System.Windows.Forms;
using Microsoft.Win32;

[assembly: AssemblyTitle("Campus Presense Staff")]
[assembly: AssemblyProduct("Campus Presense")]
[assembly: AssemblyDescription("Campus Presense staff portal and offline scanner")]
[assembly: AssemblyCompany("Campus Presense capstone team")]
[assembly: AssemblyCopyright("Campus Presense capstone project")]
[assembly: AssemblyVersion("1.1.0.0")]
[assembly: AssemblyFileVersion("1.1.0.0")]

namespace CampusPresense.Staff
{
    /// <summary>Starts up without touching WebView2 types, so the packed library can be unpacked first.</summary>
    static class Program
    {
        public const string AppName = "Campus Presense Staff";
        public const string AppId = "CampusPresenseStaff";
        public const string DefaultServer = "https://campus-presence.site/CampusPresense_2.0/";
        /// <summary>The address before the campus domain; a saved copy of it is moved to DefaultServer.</summary>
        public const string OldServer = "https://evsu-campuspresence.duckdns.org/CampusPresense_2.0/";
        public const string WebViewVersion = "1.0.4191.47";
        public static string DataDir;
        public static string RuntimeDir;
        public static bool Portable;

        [STAThread]
        static int Main(string[] args)
        {
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            string exeName = Path.GetFileNameWithoutExtension(Application.ExecutablePath);
            List<string> argList = new List<string>(args);

            if (argList.Contains("--uninstall")) return Installer.Uninstall(argList.Contains("--quiet"));
            if (argList.Contains("--install") || exeName.IndexOf("setup", StringComparison.OrdinalIgnoreCase) >= 0) return Installer.Install();

            Portable = argList.Contains("--portable") || exeName.IndexOf("portable", StringComparison.OrdinalIgnoreCase) >= 0;
            DataDir = Portable
                ? Path.Combine(Path.GetDirectoryName(Application.ExecutablePath), AppName + " Data")
                : Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), AppId);
            Directory.CreateDirectory(DataDir);

            bool firstInstance;
            using (Mutex mutex = new Mutex(true, "Local\\" + AppId + "-" + DataDir.GetHashCode().ToString("x"), out firstInstance))
            {
                if (!firstInstance) { Native.FocusOtherCopy(); return 0; }
                try
                {
                    RuntimeDir = UnpackLibraries();
                }
                catch (Exception error)
                {
                    MessageBox.Show("The app couldn't unpack its files:\n\n" + error.Message, AppName, MessageBoxButtons.OK, MessageBoxIcon.Error);
                    return 1;
                }
                AppDomain.CurrentDomain.AssemblyResolve += ResolveLibrary;
                string server = null;
                foreach (string arg in args) if (arg.StartsWith("--server=")) server = arg.Substring(9);
                return AppStart.Run(server);
            }
        }

        static string UnpackLibraries()
        {
            string dir = Path.Combine(DataDir, "runtime", WebViewVersion);
            Directory.CreateDirectory(dir);
            Assembly self = Assembly.GetExecutingAssembly();
            foreach (string name in new[] { "Microsoft.Web.WebView2.Core.dll", "Microsoft.Web.WebView2.WinForms.dll", "WebView2Loader.dll" })
            {
                string target = Path.Combine(dir, name);
                using (Stream source = self.GetManifestResourceStream(name))
                {
                    if (source == null) throw new FileNotFoundException("Missing packed file " + name);
                    if (File.Exists(target) && new FileInfo(target).Length == source.Length) continue;
                    using (FileStream output = File.Create(target)) source.CopyTo(output);
                }
            }
            return dir;
        }

        static Assembly ResolveLibrary(object sender, ResolveEventArgs args)
        {
            string file = Path.Combine(RuntimeDir, new AssemblyName(args.Name).Name + ".dll");
            return File.Exists(file) ? Assembly.LoadFrom(file) : null;
        }
    }

    /// <summary>Settings saved as "key=value" lines in settings.ini (server address, window size).</summary>
    static class Settings
    {
        static readonly Dictionary<string, string> values = new Dictionary<string, string>();
        static string FilePath { get { return Path.Combine(Program.DataDir, "settings.ini"); } }

        public static void Load()
        {
            values.Clear();
            if (!File.Exists(FilePath)) return;
            foreach (string line in File.ReadAllLines(FilePath))
            {
                int eq = line.IndexOf('=');
                if (eq > 0) values[line.Substring(0, eq).Trim()] = line.Substring(eq + 1).Trim();
            }
        }
        public static string Get(string key, string fallback)
        {
            string value;
            return values.TryGetValue(key, out value) && value != "" ? value : fallback;
        }
        public static void Set(string key, string value)
        {
            values[key] = value;
            List<string> lines = new List<string>();
            foreach (KeyValuePair<string, string> pair in values) lines.Add(pair.Key + "=" + pair.Value);
            try { File.WriteAllLines(FilePath, lines); } catch (IOException) { }
        }
    }

    static class AppStart
    {
        public static int Run(string serverOverride)
        {
            Settings.Load();
            if (serverOverride != null) Settings.Set("server", Server.Normalize(serverOverride));
            try
            {
                Microsoft.Web.WebView2.Core.CoreWebView2Environment.SetLoaderDllFolderPath(Program.RuntimeDir);
                Microsoft.Web.WebView2.Core.CoreWebView2Environment.GetAvailableBrowserVersionString();
            }
            catch (Exception)
            {
                if (MessageBox.Show("This app needs Microsoft Edge WebView2, which is part of Windows 10 and 11 but is missing on this PC.\n\nOpen the download page now?",
                    Program.AppName, MessageBoxButtons.YesNo, MessageBoxIcon.Warning) == DialogResult.Yes)
                    Process.Start("https://go.microsoft.com/fwlink/p/?LinkId=2124703");
                return 1;
            }
            Application.Run(new MainWindow());
            return 0;
        }
    }

    static class Server
    {
        /// <summary>"evsu.example.org/CampusPresense_2.0" → "https://evsu.example.org/CampusPresense_2.0/".</summary>
        public static string Normalize(string address)
        {
            address = (address ?? "").Trim();
            if (address == "") return Program.DefaultServer;
            if (!address.StartsWith("http://", StringComparison.OrdinalIgnoreCase) && !address.StartsWith("https://", StringComparison.OrdinalIgnoreCase)) address = "https://" + address;
            if (!address.EndsWith("/")) address += "/";
            return address;
        }
        public static string Base { get { var saved = Normalize(Settings.Get("server", Program.DefaultServer)); return string.Equals(saved, Program.OldServer, StringComparison.OrdinalIgnoreCase) ? Program.DefaultServer : saved; } }
        public static string Page(string path) { return Base + path; }
        /// <summary>Pages the staff app may show: the staff portal, its files, sign-out and the legal pages.</summary>
        public static bool IsStaffPage(string url)
        {
            Uri target, home;
            if (!Uri.TryCreate(url, UriKind.Absolute, out target) || !Uri.TryCreate(Base, UriKind.Absolute, out home)) return true;
            if (target.Scheme == "about" || target.Scheme == "data" || target.Scheme == "blob") return true;
            string path = target.AbsolutePath.Substring(Math.Min(home.AbsolutePath.Length, target.AbsolutePath.Length)).ToLowerInvariant();
            foreach (string allowed in new[] { "admin/", "assets/", "uploads/", "logout.php", "terms.php", "privacy.php", "about.php" })
                if (path.StartsWith(allowed)) return true;
            return false;
        }

        /// <summary>True for addresses inside the campus site (same server and folder).</summary>
        public static bool IsInside(string url)
        {
            Uri target, home;
            if (!Uri.TryCreate(url, UriKind.Absolute, out target) || !Uri.TryCreate(Base, UriKind.Absolute, out home)) return false;
            if (target.Scheme == "about" || target.Scheme == "data" || target.Scheme == "blob") return true;
            return Uri.Compare(target, home, UriComponents.SchemeAndServer, UriFormat.Unescaped, StringComparison.OrdinalIgnoreCase) == 0
                && target.AbsolutePath.StartsWith(home.AbsolutePath, StringComparison.OrdinalIgnoreCase);
        }
    }

    class MainWindow : Form
    {
        readonly Microsoft.Web.WebView2.WinForms.WebView2 web = new Microsoft.Web.WebView2.WinForms.WebView2();
        readonly Label status = new Label();
        bool fullScreen;
        string lastUri = "";
        bool triedOfflineScanner;
        FormWindowState stateBeforeFullScreen;
        FormBorderStyle borderBeforeFullScreen;
        const int MenuOffline = 0x1001, MenuReload = 0x1002, MenuServer = 0x1003, MenuFullScreen = 0x1004, MenuAbout = 0x1005;

        public MainWindow()
        {
            Text = Program.AppName + (Program.Portable ? " (portable)" : "");
            try { Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath); } catch (Exception) { }
            MinimumSize = new Size(420, 520);
            StartPosition = FormStartPosition.Manual;
            Rectangle area = Screen.PrimaryScreen.WorkingArea;
            Rectangle saved = ParseBounds(Settings.Get("bounds", ""));
            Bounds = saved != Rectangle.Empty && IsOnScreen(saved) ? saved : new Rectangle(area.X + area.Width / 10, area.Y + area.Height / 12, area.Width * 8 / 10, area.Height * 10 / 12);
            if (Settings.Get("maximized", "0") == "1") WindowState = FormWindowState.Maximized;
            BackColor = Color.FromArgb(31, 29, 34);
            KeyPreview = true;

            status.Dock = DockStyle.Fill;
            status.TextAlign = ContentAlignment.MiddleCenter;
            status.ForeColor = Color.FromArgb(220, 216, 222);
            status.Font = new Font("Segoe UI", 11f);
            status.Text = "Opening Campus Presense…";
            web.Dock = DockStyle.Fill;
            web.DefaultBackgroundColor = Color.FromArgb(31, 29, 34);
            Controls.Add(web);
            Controls.Add(status);
            status.BringToFront();

            Load += async (s, e) =>
            {
                try
                {
                    var options = new Microsoft.Web.WebView2.Core.CoreWebView2EnvironmentOptions();
                    var environment = await Microsoft.Web.WebView2.Core.CoreWebView2Environment.CreateAsync(null, Path.Combine(Program.DataDir, "WebView2"), options);
                    await web.EnsureCoreWebView2Async(environment);
                    SetUpBrowser();
                    web.CoreWebView2.Navigate(Server.Page("admin/dashboard.php"));
                }
                catch (Exception error)
                {
                    status.Text = "The app couldn't start its browser part:\n" + error.Message;
                }
            };
            FormClosing += (s, e) =>
            {
                if (fullScreen) ToggleFullScreen();
                Settings.Set("maximized", WindowState == FormWindowState.Maximized ? "1" : "0");
                Rectangle b = WindowState == FormWindowState.Normal ? Bounds : RestoreBounds;
                Settings.Set("bounds", b.X + "," + b.Y + "," + b.Width + "," + b.Height);
            };
        }

        void SetUpBrowser()
        {
            var core = web.CoreWebView2;
            core.Settings.AreDevToolsEnabled = false;
            core.Settings.IsStatusBarEnabled = false;
            core.Settings.AreBrowserAcceleratorKeysEnabled = true;
            core.Settings.UserAgent = core.Settings.UserAgent + " CampusPresenseStaff/1.1";
            core.DocumentTitleChanged += (s, e) =>
            {
                string title = core.DocumentTitle;
                Text = (string.IsNullOrEmpty(title) || title.StartsWith("http") || title.StartsWith("about:") || title.StartsWith("data:") ? Program.AppName : title.Replace(" | Campus Presense", "") + " — " + Program.AppName) + (Program.Portable ? " (portable)" : "");
            };
            // Stay inside the campus site; anything else opens in the normal browser.
            core.NavigationStarting += (s, e) =>
            {
                if (!Server.IsInside(e.Uri)) { e.Cancel = true; OpenOutside(e.Uri); return; }
                // Staff only: the landing page, student sign-in and student portal lead to the staff sign-in.
                if (!Server.IsStaffPage(e.Uri)) { e.Cancel = true; core.Navigate(Server.Page("admin/login.php")); }
            };
            core.NewWindowRequested += (s, e) =>
            {
                e.Handled = true;
                if (Server.IsInside(e.Uri)) core.Navigate(e.Uri); else OpenOutside(e.Uri);
            };
            core.NavigationStarting += (s, e) => { lastUri = e.Uri; };
            core.NavigationCompleted += (s, e) =>
            {
                status.Visible = false;
                if (e.IsSuccess) { if (!lastUri.StartsWith("data:") && !lastUri.StartsWith("about:")) triedOfflineScanner = false; return; }
                var why = e.WebErrorStatus;
                if (why == Microsoft.Web.WebView2.Core.CoreWebView2WebErrorStatus.OperationCanceled) return;
                // No internet: open the Offline Scanner saved on this PC (taps and temporary users work there and sync later).
                // Its top bar says the other features need internet. Only if it isn't saved yet, show the short page below.
                if (!triedOfflineScanner && lastUri.IndexOf("offline_scanner.php", StringComparison.OrdinalIgnoreCase) < 0)
                {
                    triedOfflineScanner = true;
                    core.Navigate(Server.Page("admin/offline_scanner.php"));
                    return;
                }
                ShowOfflinePage(why.ToString());
            };
            core.WebMessageReceived += (s, e) =>
            {
                string message = e.TryGetWebMessageAsString();
                if (message == "retry") { triedOfflineScanner = false; core.Navigate(Server.Page("admin/dashboard.php")); }
                else if (message == "offline-scanner") core.Navigate(Server.Page("admin/offline_scanner.php"));
                else if (message == "server") ChangeServer();
            };
        }

        static void OpenOutside(string url)
        {
            if (url.StartsWith("http://") || url.StartsWith("https://") || url.StartsWith("mailto:") || url.StartsWith("tel:"))
                try { Process.Start(url); } catch (Exception) { }
        }

        /// <summary>
        /// Only when nothing is saved on this PC yet (not even the Offline Scanner): a bar along the top, like the site's own
        /// offline bar, with the Offline Scanner button. It tries again by itself as soon as the server answers.
        /// </summary>
        void ShowOfflinePage(string reason)
        {
            string server = System.Net.WebUtility.HtmlEncode(Server.Base);
            string html = "<!doctype html><html><head><meta charset='utf-8'><title>No internet | Campus Presense</title><style>"
                + "body{margin:0;min-height:100vh;background:#1f1d22;color:#ecebee;font:14px 'Segoe UI',sans-serif}"
                + ".bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;padding:10px 18px;background:#f6c453;color:#3b2a00;font-weight:600}"
                + ".bar span{flex:1;min-width:240px}button{padding:6px 14px;border:0;border-radius:999px;font:700 13px 'Segoe UI';cursor:pointer}"
                + ".main{background:#fff;color:#8a5a00}.alt{background:transparent;color:#3b2a00;border:1px solid rgba(59,42,0,.4)}"
                + ".note{max-width:620px;margin:40px auto;padding:0 24px;color:#b9b3bc;line-height:1.6}.note a{color:#ecebee;cursor:pointer;text-decoration:underline}small{color:#7d7682}</style></head><body>"
                + "<div class='bar' role='status'><span>No internet connection. Other features need internet, but you can keep recording gate taps and adding temporary users in the Offline Scanner.</span>"
                + "<button class='main' onclick=\"chrome.webview.postMessage('offline-scanner')\">Open offline scanner</button>"
                + "<button class='alt' onclick=\"chrome.webview.postMessage('retry')\">Try again</button></div>"
                + "<div class='note'><p>The Offline Scanner isn't saved on this PC yet. Open the app once while connected, and next time it opens even without internet.</p>"
                + "<p><small>Server: " + server + (reason == "Unknown" ? "" : " · " + System.Net.WebUtility.HtmlEncode(reason)) + " · <a onclick=\"chrome.webview.postMessage('server')\">Change server address</a></small></p></div>"
                // Back online: carry on by itself (a no-cors request only checks that the server answers).
                + "<script>const check=()=>fetch('" + server + "admin/login.php',{mode:'no-cors',cache:'no-store'}).then(()=>chrome.webview.postMessage('retry')).catch(()=>{});"
                + "addEventListener('online',check);setInterval(check,15000);</script>"
                + "</body></html>";
            web.CoreWebView2.NavigateToString(html);
        }

        void ChangeServer()
        {
            string value = Prompt.Show("Server address", "Address of the Campus Presense site (ask your administrator):", Server.Base);
            if (value == null) return;
            Settings.Set("server", Server.Normalize(value));
            web.CoreWebView2.Navigate(Server.Page("admin/dashboard.php"));
        }

        void ToggleFullScreen()
        {
            fullScreen = !fullScreen;
            if (fullScreen)
            {
                stateBeforeFullScreen = WindowState;
                borderBeforeFullScreen = FormBorderStyle;
                FormBorderStyle = FormBorderStyle.None;
                WindowState = FormWindowState.Normal;
                Bounds = Screen.FromControl(this).Bounds;
            }
            else
            {
                FormBorderStyle = borderBeforeFullScreen;
                WindowState = stateBeforeFullScreen;
            }
        }

        protected override bool ProcessCmdKey(ref Message msg, Keys keyData)
        {
            if (keyData == Keys.F11) { ToggleFullScreen(); return true; }
            if (keyData == Keys.Escape && fullScreen) { ToggleFullScreen(); return true; }
            return base.ProcessCmdKey(ref msg, keyData);
        }

        // Extra items in the window's title-bar menu (right-click the title bar, or Alt+Space).
        protected override void OnHandleCreated(EventArgs e)
        {
            base.OnHandleCreated(e);
            IntPtr menu = Native.GetSystemMenu(Handle, false);
            Native.AppendMenu(menu, 0x800, IntPtr.Zero, null);
            Native.AppendMenu(menu, 0, (IntPtr) MenuOffline, "Open offline scanner");
            Native.AppendMenu(menu, 0, (IntPtr) MenuReload, "Reload\tF5");
            Native.AppendMenu(menu, 0, (IntPtr) MenuFullScreen, "Full screen\tF11");
            Native.AppendMenu(menu, 0, (IntPtr) MenuServer, "Server address…");
            Native.AppendMenu(menu, 0, (IntPtr) MenuAbout, "About " + Program.AppName);
        }

        protected override void WndProc(ref Message m)
        {
            if (m.Msg == 0x112 && web.CoreWebView2 != null)
            {
                int id = m.WParam.ToInt32() & 0xFFFF;
                if (id == MenuOffline) { web.CoreWebView2.Navigate(Server.Page("admin/offline_scanner.php")); return; }
                if (id == MenuReload) { web.CoreWebView2.Reload(); return; }
                if (id == MenuFullScreen) { ToggleFullScreen(); return; }
                if (id == MenuServer) { ChangeServer(); return; }
                if (id == MenuAbout)
                {
                    MessageBox.Show(Program.AppName + " 1.1\n\nThe Campus Presense staff portal and offline gate scanner.\nServer: " + Server.Base
                        + "\nData: " + Program.DataDir + "\nBrowser engine: Microsoft Edge WebView2 " + Microsoft.Web.WebView2.Core.CoreWebView2Environment.GetAvailableBrowserVersionString()
                        + "\n\nCampus Presense capstone project, pilot testing.", "About", MessageBoxButtons.OK, MessageBoxIcon.Information);
                    return;
                }
            }
            base.WndProc(ref m);
        }

        static Rectangle ParseBounds(string text)
        {
            string[] parts = text.Split(',');
            int x, y, w, h;
            if (parts.Length == 4 && int.TryParse(parts[0], out x) && int.TryParse(parts[1], out y) && int.TryParse(parts[2], out w) && int.TryParse(parts[3], out h) && w > 300 && h > 300)
                return new Rectangle(x, y, w, h);
            return Rectangle.Empty;
        }
        static bool IsOnScreen(Rectangle r)
        {
            foreach (Screen screen in Screen.AllScreens) if (screen.WorkingArea.IntersectsWith(r)) return true;
            return false;
        }
    }

    /// <summary>A small text prompt (WinForms has none built in).</summary>
    static class Prompt
    {
        public static string Show(string title, string label, string value)
        {
            using (Form form = new Form())
            {
                form.Text = title;
                form.FormBorderStyle = FormBorderStyle.FixedDialog;
                form.StartPosition = FormStartPosition.CenterParent;
                form.MinimizeBox = form.MaximizeBox = false;
                form.ClientSize = new Size(460, 130);
                form.Font = new Font("Segoe UI", 9.5f);
                Label text = new Label { Text = label, Left = 14, Top = 14, Width = 430 };
                TextBox box = new TextBox { Text = value, Left = 14, Top = 40, Width = 430 };
                Button ok = new Button { Text = "Save", Left = 278, Top = 82, Width = 80, DialogResult = DialogResult.OK };
                Button cancel = new Button { Text = "Cancel", Left = 364, Top = 82, Width = 80, DialogResult = DialogResult.Cancel };
                form.Controls.AddRange(new Control[] { text, box, ok, cancel });
                form.AcceptButton = ok;
                form.CancelButton = cancel;
                return form.ShowDialog() == DialogResult.OK ? box.Text : null;
            }
        }
    }

    /// <summary>Installing for the current Windows user (no administrator rights needed) and uninstalling.</summary>
    static class Installer
    {
        static string InstallDir { get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Programs", Program.AppName); } }
        static string InstalledExe { get { return Path.Combine(InstallDir, Program.AppName + ".exe"); } }
        static string StartMenuLink { get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), Program.AppName + ".lnk"); } }
        static string DesktopLink { get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.DesktopDirectory), Program.AppName + ".lnk"); } }
        const string UninstallKey = @"Software\Microsoft\Windows\CurrentVersion\Uninstall\CampusPresenseStaff";

        public static int Install()
        {
            if (MessageBox.Show("Install " + Program.AppName + " for this Windows user?\n\nIt adds the app to the Start menu and the desktop. No administrator rights are needed, and you can remove it any time from Settings › Apps.",
                Program.AppName + " Setup", MessageBoxButtons.OKCancel, MessageBoxIcon.Question) != DialogResult.OK) return 1;
            try
            {
                Directory.CreateDirectory(InstallDir);
                foreach (Process running in Process.GetProcessesByName(Program.AppName))
                    try { if (string.Equals(running.MainModule.FileName, InstalledExe, StringComparison.OrdinalIgnoreCase)) { running.CloseMainWindow(); running.WaitForExit(5000); } } catch (Exception) { }
                if (!string.Equals(Application.ExecutablePath, InstalledExe, StringComparison.OrdinalIgnoreCase)) File.Copy(Application.ExecutablePath, InstalledExe, true);
                CreateShortcut(StartMenuLink, InstalledExe);
                CreateShortcut(DesktopLink, InstalledExe);
                using (RegistryKey key = Registry.CurrentUser.CreateSubKey(UninstallKey))
                {
                    key.SetValue("DisplayName", Program.AppName);
                    key.SetValue("DisplayVersion", "1.1.0");
                    key.SetValue("Publisher", "Campus Presense capstone team");
                    key.SetValue("DisplayIcon", InstalledExe + ",0");
                    key.SetValue("InstallLocation", InstallDir);
                    key.SetValue("UninstallString", "\"" + InstalledExe + "\" --uninstall");
                    key.SetValue("QuietUninstallString", "\"" + InstalledExe + "\" --uninstall --quiet");
                    key.SetValue("EstimatedSize", (int) (new FileInfo(InstalledExe).Length / 1024), RegistryValueKind.DWord);
                    key.SetValue("NoModify", 1, RegistryValueKind.DWord);
                    key.SetValue("NoRepair", 1, RegistryValueKind.DWord);
                }
            }
            catch (Exception error)
            {
                MessageBox.Show("Installing didn't work:\n\n" + error.Message, Program.AppName + " Setup", MessageBoxButtons.OK, MessageBoxIcon.Error);
                return 1;
            }
            if (MessageBox.Show(Program.AppName + " is installed.\n\nOpen it now?", Program.AppName + " Setup", MessageBoxButtons.YesNo, MessageBoxIcon.Information) == DialogResult.Yes)
                Process.Start(InstalledExe);
            return 0;
        }

        public static int Uninstall(bool quiet)
        {
            string dataDir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), Program.AppId);
            bool removeData = false;
            if (!quiet)
            {
                DialogResult answer = MessageBox.Show("Remove " + Program.AppName + " from this computer?\n\nYes: remove the app and its saved data (including offline scans that haven't synced).\nNo: remove the app but keep its data.\nCancel: keep everything.",
                    Program.AppName, MessageBoxButtons.YesNoCancel, MessageBoxIcon.Question, MessageBoxDefaultButton.Button2);
                if (answer == DialogResult.Cancel) return 1;
                removeData = answer == DialogResult.Yes;
            }
            foreach (string link in new[] { StartMenuLink, DesktopLink }) try { if (File.Exists(link)) File.Delete(link); } catch (Exception) { }
            try { Registry.CurrentUser.DeleteSubKeyTree(UninstallKey, false); } catch (Exception) { }
            // The running .exe can't delete itself: a short command does it a moment after this closes.
            string command = "/c timeout /t 2 /nobreak >nul & rmdir /s /q \"" + InstallDir + "\"" + (removeData ? " & rmdir /s /q \"" + dataDir + "\"" : "");
            Process.Start(new ProcessStartInfo("cmd.exe", command) { CreateNoWindow = true, UseShellExecute = false, WindowStyle = ProcessWindowStyle.Hidden });
            if (!quiet) MessageBox.Show(Program.AppName + " was removed.", Program.AppName, MessageBoxButtons.OK, MessageBoxIcon.Information);
            return 0;
        }

        static void CreateShortcut(string linkPath, string target)
        {
            Type shellType = Type.GetTypeFromProgID("WScript.Shell");
            object shell = Activator.CreateInstance(shellType);
            object link = shellType.InvokeMember("CreateShortcut", BindingFlags.InvokeMethod, null, shell, new object[] { linkPath });
            Type linkType = link.GetType();
            linkType.InvokeMember("TargetPath", BindingFlags.SetProperty, null, link, new object[] { target });
            linkType.InvokeMember("WorkingDirectory", BindingFlags.SetProperty, null, link, new object[] { Path.GetDirectoryName(target) });
            linkType.InvokeMember("IconLocation", BindingFlags.SetProperty, null, link, new object[] { target + ",0" });
            linkType.InvokeMember("Description", BindingFlags.SetProperty, null, link, new object[] { "Campus Presense staff portal and offline scanner" });
            linkType.InvokeMember("Save", BindingFlags.InvokeMethod, null, link, null);
            Marshal.FinalReleaseComObject(link);
            Marshal.FinalReleaseComObject(shell);
        }
    }

    static class Native
    {
        [DllImport("user32.dll")] public static extern IntPtr GetSystemMenu(IntPtr hWnd, bool revert);
        [DllImport("user32.dll", CharSet = CharSet.Unicode)] public static extern bool AppendMenu(IntPtr hMenu, int flags, IntPtr id, string text);
        [DllImport("user32.dll")] static extern bool SetForegroundWindow(IntPtr hWnd);
        [DllImport("user32.dll")] static extern bool ShowWindow(IntPtr hWnd, int cmd);

        /// <summary>Brings the copy that's already open to the front instead of opening a second one.</summary>
        public static void FocusOtherCopy()
        {
            Process me = Process.GetCurrentProcess();
            foreach (Process other in Process.GetProcessesByName(me.ProcessName))
            {
                if (other.Id == me.Id || other.MainWindowHandle == IntPtr.Zero) continue;
                ShowWindow(other.MainWindowHandle, 9);
                SetForegroundWindow(other.MainWindowHandle);
                return;
            }
        }
    }
}
