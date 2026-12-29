using System.Globalization;
using System.Windows.Forms;
using Platform.Agent.Protocol;

namespace Platform.Agent.Tests;

internal static class Localization
{
    [STAThread]
    public static void Main()
    {
        Application.SetHighDpiMode(HighDpiMode.PerMonitorV2);
        Application.EnableVisualStyles();
        foreach (var culture in new[] { "ru-RU", "en-US", "fr-FR" })
        {
            CultureInfo.CurrentUICulture = CultureInfo.GetCultureInfo(culture);
            var ru = culture == "ru-RU";
            foreach (var theme in new[] { AgentTheme.Light, AgentTheme.Dark })
            {
                // Never show the form or start its event loop. No service, enrollment or registry writes.
                using var form = new MainForm(theme);
                Check(form.Text.Contains(ru ? "Учебный компьютер" : "Classroom PC"));
                var controls = Descendants(form).ToArray();
                Check(controls.OfType<ComboBox>().Single().AccessibleName == (ru ? "Цветовая тема" : "Color theme"));
                Check(controls.OfType<Button>().Any(b => b.Text == (ru ? "Завершить сессию" : "End session")));
                Check(controls.All(c => ru || !c.Text.Any(ch => ch is >= 'А' and <= 'я' or 'ё' or 'Ё')));
            }

            var status = new AgentStatus(null, "123", "Lab", "confirmed", "SYNCING_IN", null, null,
                true, false, false, false, false, new SessionProgress("sync_in", 2, 5), null);
            Check(AgentText.DeviceDetails(status).Contains(ru ? "подтверждена" : "confirmed"));
            Check(AgentText.SessionStatus(status).Contains(ru ? "Загружаются документы" : "Downloading documents"));
            Check(AgentText.DocumentStatus(status).EndsWith("2/5", StringComparison.Ordinal));
            var failure = new SessionError("local_io_error", "private detail", DateTimeOffset.UtcNow);
            var error = AgentText.DocumentStatus(status with { RecoveryPending = true, LastError = failure });
            Check(error.Contains(ru ? "Ошибка чтения" : "Cannot read"));
            Check(!error.Contains(failure.Message) && !AgentText.ErrorText(failure.Message).Contains(failure.Message));
        }
        Console.WriteLine("PASS Agent localization, status and error handling");
    }

    private static IEnumerable<Control> Descendants(Control parent) =>
        parent.Controls.Cast<Control>().SelectMany(child => Descendants(child).Prepend(child));

    private static void Check(bool success, [System.Runtime.CompilerServices.CallerArgumentExpression(nameof(success))] string? expression = null)
    {
        if (!success) throw new InvalidOperationException(expression);
    }
}
