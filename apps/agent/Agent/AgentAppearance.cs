using System.Drawing;
using System.Drawing.Drawing2D;
using System.Security;
using System.Text.Json;
using System.Windows.Forms;
using Microsoft.Win32;

namespace Platform.Agent;

internal enum AgentTheme { System, Light, Dark }

internal sealed record AgentAppearance(
    Color Background, Color Surface, Color Secondary, Color Hover, Color Border, Color Focus,
    Color Text, Color Muted, Color Disabled, Color Accent, Color AccentHover, Color OnAccent,
    Color Danger, Color DangerHover, Color OnDanger, Color ErrorText, Color SuccessText)
{
    private const string Preferences = @"Software\Platform\Agent";
    private const string WindowsAppearance = @"Software\Microsoft\Windows\CurrentVersion\Themes\Personalize";
    private static readonly Lazy<AgentAppearance> Light = new(() => ReadPalette(dark: false));
    private static readonly Lazy<AgentAppearance> Dark = new(() => ReadPalette(dark: true));

    internal static AgentTheme ReadTheme() =>
        ReadRegistry(Preferences, "Theme") is string setting &&
        Enum.TryParse<AgentTheme>(setting, out var theme) && Enum.IsDefined(theme)
            ? theme : AgentTheme.System;

    internal static void SaveTheme(AgentTheme theme)
    {
        try
        {
            using var key = Registry.CurrentUser.CreateSubKey(Preferences);
            key.SetValue("Theme", theme.ToString());
        }
        catch (Exception failure) when (failure is IOException or UnauthorizedAccessException or SecurityException)
        {
            // Restricted profiles can still choose the theme for the current window.
        }
    }

    private static object? ReadRegistry(string path, string name)
    {
        try
        {
            using var key = Registry.CurrentUser.OpenSubKey(path);
            return key?.GetValue(name);
        }
        catch (Exception failure) when (failure is IOException or UnauthorizedAccessException or SecurityException)
        {
            return null;
        }
    }

    internal static AgentAppearance For(AgentTheme theme)
    {
        if (SystemInformation.HighContrast)
            return new(SystemColors.Window, SystemColors.Window, SystemColors.Control, SystemColors.ControlLight,
                SystemColors.WindowText, SystemColors.Highlight, SystemColors.WindowText, SystemColors.WindowText,
                SystemColors.GrayText, SystemColors.Highlight, SystemColors.Highlight, SystemColors.HighlightText,
                SystemColors.Highlight, SystemColors.Highlight, SystemColors.HighlightText,
                SystemColors.WindowText, SystemColors.WindowText);

        var dark = theme == AgentTheme.Dark ||
            theme == AgentTheme.System && ReadRegistry(WindowsAppearance, "AppsUseLightTheme") is 0;
        return dark ? Dark.Value : Light.Value;
    }

    private static AgentAppearance ReadPalette(bool dark)
    {
        using var resource = typeof(AgentAppearance).Assembly.GetManifestResourceStream("Platform.Agent.DesignTokens")
            ?? throw new InvalidOperationException("Platform design tokens are missing.");
        using var document = JsonDocument.Parse(resource);
        var colors = document.RootElement.GetProperty("global").GetProperty("Colors");
        var neutral = colors.GetProperty("Neutral");
        var palette = dark ? colors.GetProperty("Dark") : neutral;
        var states = colors.GetProperty("Component States").GetProperty(dark ? "Dark" : "Light");
        var status = colors.GetProperty("Status");
        var danger = status.GetProperty("Danger");
        var white = Token(neutral, "White");
        Color StatusText(string key) => dark
            ? Token(colors.GetProperty("Dark Status").GetProperty(key), "Text")
            : Token(status.GetProperty(key), "700");

        return new(
            Token(palette, dark ? "Background" : "App Background"),
            dark ? Token(palette, "Surface") : Token(colors.GetProperty("Surface"), "Card"),
            Token(palette, "Surface Secondary"), Token(palette, "Surface Hover"),
            Token(palette, "Border Default"), dark ? Token(palette, "Focus Border") : Token(states, "Border Focus"),
            Token(palette, "Text Primary"), Token(palette, "Text Secondary"), Token(states, "Disabled Text"),
            Token(colors.GetProperty("Primary"), "500"), Token(states, "Hover Primary"), white,
            Token(danger, "700"), Token(danger, "800"), white, StatusText("Danger"), StatusText("Success"));
    }

    private static Color Token(JsonElement group, string key) =>
        ColorTranslator.FromHtml(group.GetProperty(key).GetProperty("$value").GetString()
            ?? throw new InvalidOperationException($"Design color '{key}' has no value."));

    internal static GraphicsPath RoundedRectangle(float width, float height, float radius)
    {
        var path = new GraphicsPath();
        var diameter = Math.Min(radius * 2, Math.Min(width, height));
        path.AddArc(0, 0, diameter, diameter, 180, 90);
        path.AddArc(width - diameter, 0, diameter, diameter, 270, 90);
        path.AddArc(width - diameter, height - diameter, diameter, diameter, 0, 90);
        path.AddArc(0, height - diameter, diameter, diameter, 90, 90);
        path.CloseFigure();
        return path;
    }
}

internal sealed class AgentCard : GroupBox
{
    private Color _borderColor;

    internal void SetBorderColor(Color color)
    {
        _borderColor = color;
        Invalidate();
    }

    internal AgentCard()
    {
        SetStyle(ControlStyles.UserPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw, true);
    }

    protected override void OnPaint(PaintEventArgs e)
    {
        var graphics = e.Graphics;
        graphics.Clear(Parent?.BackColor ?? BackColor);
        graphics.SmoothingMode = SmoothingMode.AntiAlias;
        var width = ClientSize.Width - 1;
        var height = ClientSize.Height - 1;
        if (width <= 0 || height <= 0) return;
        using var path = AgentAppearance.RoundedRectangle(width, height, LogicalToDeviceUnits(16));
        using var surface = new SolidBrush(BackColor);
        using var border = new Pen(_borderColor);
        graphics.FillPath(surface, path);
        graphics.DrawPath(border, path);
        TextRenderer.DrawText(graphics, Text, Font, new Point(LogicalToDeviceUnits(16), LogicalToDeviceUnits(10)),
            ForeColor, TextFormatFlags.NoPadding);
    }
}

internal sealed class AgentButton : Button
{
    private AgentAppearance? _appearance;
    private bool _primary;
    private bool _danger;
    private bool _hover;
    private bool _pressed;

    internal AgentButton()
    {
        SetStyle(ControlStyles.UserPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw, true);
        FlatStyle = FlatStyle.Flat;
    }

    internal void ApplyAppearance(AgentAppearance appearance, bool primary = false, bool danger = false)
    {
        _appearance = appearance;
        _primary = primary;
        _danger = danger;
        Invalidate();
    }

    protected override void OnPaint(PaintEventArgs e)
    {
        if (_appearance is not { } appearance || Width < 2 || Height < 2)
        {
            base.OnPaint(e);
            return;
        }
        var graphics = e.Graphics;
        graphics.Clear(Parent?.BackColor ?? appearance.Surface);
        graphics.SmoothingMode = SmoothingMode.AntiAlias;
        var filled = Enabled && (_primary || _danger);
        var highlighted = Enabled && (_hover || _pressed);
        var background = filled
            ? _danger ? (highlighted ? appearance.DangerHover : appearance.Danger)
                      : (highlighted ? appearance.AccentHover : appearance.Accent)
            : highlighted ? appearance.Hover : appearance.Secondary;
        var text = !Enabled ? appearance.Disabled
            : filled ? (_danger ? appearance.OnDanger : appearance.OnAccent) : appearance.Text;
        using var outline = new Pen(Focused && ShowFocusCues ? appearance.Focus
            : filled ? background : appearance.Border);
        using var fill = new SolidBrush(background);
        using var path = AgentAppearance.RoundedRectangle(Width - 1, Height - 1, LogicalToDeviceUnits(9));
        graphics.FillPath(fill, path);
        graphics.DrawPath(outline, path);
        TextRenderer.DrawText(graphics, Text, Font, ClientRectangle, text,
            TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter | TextFormatFlags.EndEllipsis);
    }

    protected override void OnMouseEnter(EventArgs e) { base.OnMouseEnter(e); _hover = true; Invalidate(); }
    protected override void OnMouseLeave(EventArgs e) { base.OnMouseLeave(e); _hover = false; Invalidate(); }
    protected override void OnMouseDown(MouseEventArgs e) { base.OnMouseDown(e); _pressed = e.Button == MouseButtons.Left; Invalidate(); }
    protected override void OnMouseUp(MouseEventArgs e) { base.OnMouseUp(e); _pressed = false; Invalidate(); }
    protected override void OnMouseCaptureChanged(EventArgs e) { base.OnMouseCaptureChanged(e); _pressed = false; Invalidate(); }
    protected override void OnGotFocus(EventArgs e) { base.OnGotFocus(e); Invalidate(); }
    protected override void OnLostFocus(EventArgs e) { base.OnLostFocus(e); Invalidate(); }
}
