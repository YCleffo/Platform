using System.Drawing;
using System.Text.Json;
using System.Windows.Forms;
using Microsoft.Win32;
using Platform.Agent.Protocol;

namespace Platform.Agent;

public sealed class MainForm : Form
{
    private readonly Label _serviceStatusLabel;
    private readonly Label _deviceNumberLabel;
    private readonly Label _sessionStatusLabel;
    private readonly Label _studentLabel;
    private readonly Label _syncInfoLabel;
    private readonly StatusStrip _statusStrip;
    private readonly ToolStripStatusLabel _footerStatus;
    private readonly System.Windows.Forms.Timer _pollTimer;
    private readonly AgentButton _enrollButton;
    private readonly AgentButton _endSessionButton;
    private readonly AgentButton _refreshButton;
    private readonly Panel _header;
    private readonly TableLayoutPanel _layout;
    private readonly Label _title;
    private readonly Label _themeLabel;
    private readonly ComboBox _themeSelector;
    private readonly AgentCard[] _cards;
    private AgentTheme _theme;
    private AgentAppearance _appearance;
    private ServiceView _serviceView;
    private AgentStatus? _lastStatus;
    private readonly CancellationTokenSource _lifetime = new();
    private CancellationTokenSource? _query;
    private bool _actionPending;

    private enum ServiceView { Checking, Connected, Disconnected, Unavailable }

    internal MainForm(AgentTheme? initialTheme)
    {
        Text = AgentText.Title;
        AutoScaleDimensions = new SizeF(96, 96);
        AutoScaleMode = AutoScaleMode.Dpi;
        ClientSize = new Size(620, 470);
        MinimumSize = SizeFromClientSize(new Size(544, 470));
        StartPosition = FormStartPosition.CenterScreen;
        Font = new Font("Segoe UI", 9.5f, FontStyle.Regular);
        _theme = initialTheme ?? AgentAppearance.ReadTheme();
        _appearance = AgentAppearance.For(_theme);

        _header = new Panel
        {
            Dock = DockStyle.Top,
            Height = 68,
            Padding = new Padding(16, 8, 16, 8)
        };
        _title = new Label
        {
            Text = "Platform Agent",
            Font = new Font("Segoe UI", 14f, FontStyle.Bold),
            AutoSize = true,
            Location = new Point(16, 10)
        };
        _serviceStatusLabel = new Label
        {
            Text = AgentText.CheckingService,
            Font = new Font("Segoe UI", 9f, FontStyle.Regular),
            AutoSize = true,
            Location = new Point(17, 38)
        };
        var themePanel = new Panel { Dock = DockStyle.Right, Width = 152 };
        _themeLabel = new Label { Text = AgentText.Theme, AutoSize = true, Dock = DockStyle.Top };
        _themeSelector = new ComboBox
        {
            AccessibleName = AgentText.ThemeLabel,
            DropDownStyle = ComboBoxStyle.DropDownList,
            DrawMode = DrawMode.OwnerDrawFixed,
            FlatStyle = FlatStyle.Flat,
            Dock = DockStyle.Bottom
        };
        _themeSelector.Items.AddRange([AgentText.SystemTheme, AgentText.LightTheme, AgentText.DarkTheme]);
        _themeSelector.SelectedIndex = (int)_theme;
        _themeSelector.DrawItem += DrawThemeOption;
        themePanel.Controls.Add(_themeSelector);
        themePanel.Controls.Add(_themeLabel);
        _header.Controls.Add(themePanel);
        _header.Controls.Add(_title);
        _header.Controls.Add(_serviceStatusLabel);

        _layout = new TableLayoutPanel
        {
            Dock = DockStyle.Fill,
            ColumnCount = 1,
            RowCount = 3,
            Padding = new Padding(12)
        };
        _layout.RowStyles.Add(new RowStyle(SizeType.Absolute, 112));
        _layout.RowStyles.Add(new RowStyle(SizeType.Absolute, 142));
        _layout.RowStyles.Add(new RowStyle(SizeType.Percent, 100));

        var deviceGroup = new AgentCard
        {
            Text = AgentText.Device,
            Dock = DockStyle.Fill,
            Font = new Font("Segoe UI", 10.5f, FontStyle.Bold)
        };
        _deviceNumberLabel = new Label
        {
            Text = AgentText.DeviceLoading,
            Font = new Font("Segoe UI", 9f, FontStyle.Regular),
            Location = new Point(16, 37),
            AutoSize = true
        };
        deviceGroup.Controls.Add(_deviceNumberLabel);

        var sessionGroup = new AgentCard
        {
            Text = AgentText.Session,
            Dock = DockStyle.Fill,
            Font = new Font("Segoe UI", 10.5f, FontStyle.Bold)
        };
        _sessionStatusLabel = new Label
        {
            Text = AgentText.WaitingForStatus,
            Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
            Location = new Point(16, 37),
            AutoSize = true
        };
        _studentLabel = new Label
        {
            Text = AgentText.Student(null),
            Font = new Font("Segoe UI", 9f, FontStyle.Regular),
            Location = new Point(16, 63),
            AutoSize = true
        };
        _syncInfoLabel = new Label
        {
            Text = AgentText.WaitingForDocuments,
            Font = new Font("Segoe UI", 9f, FontStyle.Regular),
            Location = new Point(16, 87),
            AutoSize = true
        };
        sessionGroup.Controls.Add(_sessionStatusLabel);
        sessionGroup.Controls.Add(_studentLabel);
        sessionGroup.Controls.Add(_syncInfoLabel);

        var actionsGroup = new AgentCard
        {
            Text = AgentText.Actions,
            Dock = DockStyle.Fill,
            Padding = new Padding(12, 24, 12, 8),
            Font = new Font("Segoe UI", 10.5f, FontStyle.Bold)
        };
        var actionsPanel = new FlowLayoutPanel
        {
            Dock = DockStyle.Fill,
            AutoScroll = true
        };
        _enrollButton = new AgentButton
        {
            Text = AgentText.Enroll,
            Size = new Size(158, 38),
            Font = new Font("Segoe UI", 9f, FontStyle.Regular),
            Enabled = false
        };
        _enrollButton.Click += OnEnrollClicked;

        _endSessionButton = new AgentButton
        {
            Text = AgentText.EndSession,
            Size = new Size(154, 38),
            Font = new Font("Segoe UI", 9f, FontStyle.Regular),
            Enabled = false
        };
        _endSessionButton.Click += OnEndSessionClicked;

        _refreshButton = new AgentButton
        {
            Text = AgentText.Refresh,
            Size = new Size(134, 38),
            Font = new Font("Segoe UI", 9f, FontStyle.Regular)
        };
        _refreshButton.Click += async (_, _) => await QueryServiceStatusAsync();

        actionsPanel.Controls.Add(_enrollButton);
        actionsPanel.Controls.Add(_endSessionButton);
        actionsPanel.Controls.Add(_refreshButton);
        actionsGroup.Controls.Add(actionsPanel);

        _cards = [deviceGroup, sessionGroup, actionsGroup];
        for (var index = 0; index < _cards.Length; index++) _layout.Controls.Add(_cards[index], 0, index);

        // Footer
        _statusStrip = new StatusStrip();
        _footerStatus = new ToolStripStatusLabel(AgentText.CheckingConnection);
        _statusStrip.Items.Add(_footerStatus);

        Controls.Add(_layout);
        Controls.Add(_header);
        Controls.Add(_statusStrip);

        _layout.BackColor = _appearance.Background;
        _themeSelector.SelectedIndexChanged += (_, _) =>
        {
            if (_themeSelector.SelectedIndex < 0) return;
            _theme = (AgentTheme)_themeSelector.SelectedIndex;
            AgentAppearance.SaveTheme(_theme);
            ApplyAppearance();
        };
        _endSessionButton.EnabledChanged += (_, _) => StyleActions();
        _enrollButton.EnabledChanged += (_, _) => StyleActions();
        ApplyAppearance();

        // Timer
        _pollTimer = new System.Windows.Forms.Timer { Interval = 3000 };
        _pollTimer.Tick += async (_, _) => await QueryServiceStatusAsync();
        _pollTimer.Start();
    }

    protected override async void OnShown(EventArgs e)
    {
        base.OnShown(e);
        SystemEvents.UserPreferenceChanged += OnUserPreferenceChanged;
        await QueryServiceStatusAsync();
    }

    private void OnUserPreferenceChanged(object sender, UserPreferenceChangedEventArgs e)
    {
        if (!IsHandleCreated || IsDisposed) return;
        try { BeginInvoke(ApplyAppearance); }
        catch (InvalidOperationException) when (!IsHandleCreated || IsDisposed) { }
    }

    private void ApplyAppearance()
    {
        _appearance = AgentAppearance.For(_theme);
        BackColor = _layout.BackColor = _appearance.Background;
        _header.BackColor = _statusStrip.BackColor = _appearance.Surface;
        _title.ForeColor = _deviceNumberLabel.ForeColor = _studentLabel.ForeColor = _appearance.Text;
        _themeLabel.ForeColor = _syncInfoLabel.ForeColor = _footerStatus.ForeColor = _appearance.Muted;
        _themeSelector.BackColor = _appearance.Secondary;
        _themeSelector.ForeColor = _appearance.Text;
        _themeSelector.Invalidate();
        foreach (var card in _cards)
        {
            card.BackColor = _appearance.Surface;
            card.ForeColor = _appearance.Text;
            card.SetBorderColor(_appearance.Border);
        }
        ApplyStatusColors();
        StyleActions();
    }

    private void DrawThemeOption(object? sender, DrawItemEventArgs e)
    {
        var index = e.Index >= 0 ? e.Index : _themeSelector.SelectedIndex;
        if (index < 0) return;
        var selected = (e.State & DrawItemState.Selected) != 0 && (e.State & DrawItemState.ComboBoxEdit) == 0;
        using var fill = new SolidBrush(selected ? _appearance.Hover : _appearance.Secondary);
        e.Graphics.FillRectangle(fill, e.Bounds);
        var bounds = e.Bounds;
        bounds.X += LogicalToDeviceUnits(6);
        bounds.Width -= LogicalToDeviceUnits(6);
        TextRenderer.DrawText(e.Graphics, _themeSelector.Items[index]?.ToString(), _themeSelector.Font, bounds,
            _appearance.Text, TextFormatFlags.VerticalCenter | TextFormatFlags.EndEllipsis);
        if ((e.State & DrawItemState.Focus) != 0)
            ControlPaint.DrawFocusRectangle(e.Graphics, e.Bounds, _appearance.Focus, fill.Color);
    }

    private void ApplyStatusColors()
    {
        _serviceStatusLabel.ForeColor = _serviceView switch
        {
            ServiceView.Connected => _appearance.SuccessText,
            ServiceView.Unavailable => _appearance.ErrorText,
            _ => _appearance.Muted
        };
        _sessionStatusLabel.ForeColor = _lastStatus switch
        {
            { RecoveryPending: true } => _appearance.ErrorText,
            { SessionStatus: "ACTIVE" or "CLOSED" } => _appearance.SuccessText,
            _ => _appearance.Text
        };
    }

    private void StyleActions()
    {
        _enrollButton.ApplyAppearance(_appearance, primary: true);
        _endSessionButton.ApplyAppearance(_appearance, danger: true);
        _refreshButton.ApplyAppearance(_appearance);
    }

    private async Task QueryServiceStatusAsync()
    {
        if (_query is not null || _actionPending || IsDisposed || Disposing) return;
        using var query = CancellationTokenSource.CreateLinkedTokenSource(_lifetime.Token);
        _query = query;
        try
        {
            var response = await ServicePipeClient.SendAsync("status", cancellation: query.Token);
            if (query.IsCancellationRequested) return;
            if (!response.Ok || response.State is null) throw new IOException(AgentText.ServiceUnavailable);
            ApplyStatus(response.State);
            _serviceStatusLabel.Text = response.State.ServerConnected ? AgentText.Connected : AgentText.Disconnected;
            _serviceView = response.State.ServerConnected ? ServiceView.Connected : ServiceView.Disconnected;
            ApplyStatusColors();
            _footerStatus.Text = AgentText.LastUpdate(DateTime.Now);
        }
        catch (Exception failure) when (failure is IOException or OperationCanceledException or JsonException
            or UnauthorizedAccessException or System.ComponentModel.Win32Exception)
        {
            if (query.IsCancellationRequested) return;
            _lastStatus = null;
            _deviceNumberLabel.Text = AgentText.DeviceDetails(null);
            _studentLabel.Text = AgentText.Student(null);
            _sessionStatusLabel.Text = AgentText.ServiceDisconnected;
            _syncInfoLabel.Text = AgentText.DocumentsUnknown;
            _endSessionButton.Enabled = false;
            _enrollButton.Enabled = false;
            _serviceStatusLabel.Text = AgentText.ServiceUnavailable;
            _serviceView = ServiceView.Unavailable;
            ApplyStatusColors();
            _footerStatus.Text = AgentText.NoResponse;
        }
        finally
        {
            if (_query == query) _query = null;
        }
    }

    private void ApplyStatus(AgentStatus state)
    {
        _lastStatus = state;
        _deviceNumberLabel.Text = AgentText.DeviceDetails(state);
        _studentLabel.Text = AgentText.Student(state.StudentId);
        _sessionStatusLabel.Text = AgentText.SessionStatus(state);
        _syncInfoLabel.Text = AgentText.DocumentStatus(state);
        _endSessionButton.Enabled = !_actionPending && state.CanEndSession;
        _enrollButton.Enabled = !_actionPending && state.CanEnroll;
    }

    private async Task PerformAsync(string command, string? code = null, string? sessionId = null)
    {
        if (_actionPending || IsDisposed || Disposing) return;
        _actionPending = true;
        _query?.Cancel();
        _query = null;
        _endSessionButton.Enabled = _enrollButton.Enabled = false;
        try
        {
            var response = await ServicePipeClient.SendAsync(command, code, sessionId, _lifetime.Token);
            if (_lifetime.IsCancellationRequested) return;
            if (response.State is { } state) ApplyStatus(state);
            if (!response.Ok) MessageBox.Show(this, AgentText.ErrorText(response.Error ?? ""), AgentText.ActionFailed, MessageBoxButtons.OK, MessageBoxIcon.Warning);
            else _footerStatus.Text = command == "enroll" ? AgentText.Enrolled : AgentText.EndRequested;
        }
        catch (Exception failure) when (failure is IOException or OperationCanceledException or JsonException
            or UnauthorizedAccessException or System.ComponentModel.Win32Exception)
        {
            if (_lifetime.IsCancellationRequested) return;
            MessageBox.Show(this, AgentText.Unconfirmed, AgentText.Offline, MessageBoxButtons.OK, MessageBoxIcon.Warning);
        }
        finally { _actionPending = false; await QueryServiceStatusAsync(); }
    }
    private async void OnEnrollClicked(object? sender, EventArgs e)
    {
        if (_lastStatus?.CanEnroll != true) return;
        var code = PromptDialog.Show(this, _appearance, AgentText.Enrollment, AgentText.CodePrompt);
        if (!string.IsNullOrWhiteSpace(code)) await PerformAsync("enroll", code.Trim());
    }
    private async void OnEndSessionClicked(object? sender, EventArgs e)
    {
        // A modal dialog still pumps the timer. Only end the assignment the user actually saw.
        if (_lastStatus is not { CanEndSession: true, SessionId: { } sessionId }) return;
        if (MessageBox.Show(this, AgentText.ConfirmEnd, AgentText.Confirmation,
            MessageBoxButtons.YesNo, MessageBoxIcon.Question) != DialogResult.Yes) return;
        if (IsDisposed || Disposing) return;
        if (_lastStatus?.SessionId != sessionId || !_lastStatus.CanEndSession)
        {
            _footerStatus.Text = AgentText.ErrorText("session_mismatch");
            return;
        }
        await PerformAsync("end_session", sessionId: sessionId);
    }

    protected override void Dispose(bool disposing)
    {
        if (disposing && !IsDisposed)
        {
            _lifetime.Cancel();
            _lifetime.Dispose();
            SystemEvents.UserPreferenceChanged -= OnUserPreferenceChanged;
            _pollTimer.Stop();
            _pollTimer.Dispose();
        }
        base.Dispose(disposing);
    }
}

internal static class PromptDialog
{
    internal static string Show(Form owner, AgentAppearance appearance, string caption, string prompt)
    {
        using var form = new Form
        {
            FormBorderStyle = FormBorderStyle.FixedDialog,
            Text = caption,
            StartPosition = FormStartPosition.CenterParent,
            BackColor = appearance.Surface,
            ForeColor = appearance.Text,
            Font = owner.Font,
            MaximizeBox = false,
            MinimizeBox = false
        };
        var label = new Label { Left = 20, Top = 16, Text = prompt, AutoSize = true, MaximumSize = new Size(360, 0) };
        form.Controls.Add(label);
        var textBox = new TextBox
        {
            Left = 20, Top = label.Bottom + 8, Width = 360, AccessibleName = prompt,
            BackColor = appearance.Secondary, ForeColor = appearance.Text
        };
        var buttonTop = textBox.Bottom + 12;
        var okButton = new AgentButton { Text = AgentText.Ok, Left = 220, Size = new Size(75, 38), Top = buttonTop, DialogResult = DialogResult.OK };
        var cancelButton = new AgentButton { Text = AgentText.Cancel, Left = 305, Size = new Size(75, 38), Top = buttonTop, DialogResult = DialogResult.Cancel };
        form.ClientSize = new Size(400, okButton.Bottom + 16);
        okButton.ApplyAppearance(appearance, primary: true);
        cancelButton.ApplyAppearance(appearance);

        form.Controls.Add(textBox);
        form.Controls.Add(okButton);
        form.Controls.Add(cancelButton);
        form.AcceptButton = okButton;
        form.CancelButton = cancelButton;
        form.ActiveControl = textBox;

        return form.ShowDialog(owner) == DialogResult.OK ? textBox.Text : string.Empty;
    }
}

