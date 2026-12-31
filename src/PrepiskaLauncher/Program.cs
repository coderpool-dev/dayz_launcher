namespace PrepiskaLauncher;

internal static class Program
{
    [STAThread]
    private static void Main()
    {
        ApplicationConfiguration.Initialize();
        Application.Run(new MainForm(Environment.GetCommandLineArgs()));
    }
}
