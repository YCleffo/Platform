using System.Globalization;
using Platform.Agent.Protocol;

namespace Platform.Agent;

internal static class AgentText
{
    private static string Select(string ru, string en) =>
        CultureInfo.CurrentUICulture.TwoLetterISOLanguageName == "ru" ? ru : en;

    internal static string Title => Select("Platform Agent — Учебный компьютер", "Platform Agent — Classroom PC");
    internal static string CheckingService => Select("Служба: проверка подключения...", "Service: checking connection…");
    internal static string Theme => Select("Тема", "Theme");
    internal static string ThemeLabel => Select("Цветовая тема", "Color theme");
    internal static string SystemTheme => Select("Системная", "System");
    internal static string LightTheme => Select("Светлая", "Light");
    internal static string DarkTheme => Select("Тёмная", "Dark");
    internal static string Device => Select("Параметры компьютера", "Computer details");
    internal static string DeviceLoading =>
        Select("Номер: Загрузка...\nКласс: —\nСтатус агента: Ожидание", "PC number: loading…\nClassroom: —\nAgent status: waiting");
    internal static string Session => Select("Учебная сессия", "Classroom session");
    internal static string WaitingForStatus => Select("Состояние: ожидание данных", "Status: waiting for data");
    internal static string WaitingForDocuments => Select("Документы: состояние ещё не получено", "Documents: waiting for status");
    internal static string Actions => Select("Действия", "Actions");
    internal static string Enroll => Select("Привязать компьютер", "Enroll computer");
    internal static string EndSession => Select("Завершить сессию", "End session");
    internal static string Refresh => Select("Обновить статус", "Refresh status");
    internal static string CheckingConnection => Select("Проверка подключения", "Checking connection");
    internal static string Connected =>
        Select("Служба работает · сервер доступен", "Service running · server connected");
    internal static string Disconnected =>
        Select("Служба работает · нет связи с сервером", "Service running · server disconnected");
    internal static string UnknownRegistration => Select("неизвестна", "unknown");
    internal static string ServiceDisconnected => Select("Состояние: нет связи со службой", "Status: disconnected from service");
    internal static string DocumentsUnknown => Select("Документы: состояние неизвестно", "Documents: status unknown");
    internal static string ServiceUnavailable => Select("Служба недоступна", "Service unavailable");
    internal static string NoResponse =>
        Select("Нет ответа от службы Platform Agent", "No response from the Platform Agent service");
    internal static string Recovery =>
        Select("Документы сохранены локально. Требуется восстановление.", "Documents saved locally. Recovery required.");
    internal static string Downloaded => Select("Документы загружены", "Documents downloaded");
    internal static string NoSession => Select("Учебная сессия отсутствует", "No classroom session");
    internal static string AwaitingConfirmation => Select("Документы: ожидание подтверждения", "Documents: awaiting confirmation");
    internal static string ActionFailed => Select("Действие не выполнено", "Action failed");
    internal static string Enrolled => Select("Регистрация подтверждена сервером", "Server confirmed enrollment");
    internal static string EndRequested =>
        Select("Запрос завершения принят сервером", "Server accepted the request to end the session");
    internal static string Unconfirmed =>
        Select("Служба не подтвердила операцию. Обновите состояние перед повтором.", "The service did not confirm the action. Refresh the status before trying again.");
    internal static string Offline => Select("Нет связи", "Disconnected");
    internal static string Enrollment => Select("Привязка компьютера", "Computer enrollment");
    internal static string CodePrompt =>
        Select("Одноразовый код регистрации из панели преподавателя:", "One-time enrollment code from the teacher’s panel:");
    internal static string ConfirmEnd =>
        Select("Завершить учебную сессию и сохранить документы на сервере?", "End the classroom session and save documents to the server?");
    internal static string Confirmation => Select("Подтверждение", "Confirm");
    internal static string Ok => Select("ОК", "OK");
    internal static string Cancel => Select("Отмена", "Cancel");
    internal static string ConsoleTitle => Select("Консоль Platform Agent", "Platform Agent Console");
    internal static string PipeTimeout =>
        Select("Служба не отвечает по именованному каналу.", "No response from the service on the named pipe.");
    internal static string ServiceStopped => Select("Служба не запущена.", "Service is not running.");
    internal static string VerificationFailed =>
        Select("Не удалось проверить подлинность службы или её ответа.", "The service identity or response could not be verified.");

    internal static string LastUpdate(DateTime now) =>
        Select($"Последнее обновление: {now:T}", $"Last updated: {now:T}");

    internal static string DeviceDetails(AgentStatus? status)
    {
        var number = status?.DeviceNumber ?? "—";
        var classroom = status?.ClassroomName ?? "—";
        var registration = status == null ? UnknownRegistration : EnrollmentText(status.EnrollmentState);
        return Select($"Номер ПК: {number}\nКласс: {classroom}\nРегистрация: {registration}",
            $"PC number: {number}\nClassroom: {classroom}\nEnrollment: {registration}");
    }

    internal static string Student(string? id) => Select($"Ученик: {id ?? "—"}", $"Student: {id ?? "—"}");

    internal static string SessionStatus(AgentStatus state)
    {
        var status = StateText(state.SessionStatus);
        return state.TestAdapter
            ? Select($"Состояние: {status} (тестовый адаптер)", $"Status: {status} (test adapter)")
            : Select($"Состояние: {status}", $"Status: {status}");
    }

    internal static string DocumentStatus(AgentStatus state)
    {
        var documents = state.RecoveryPending ? Recovery : state.Progress switch
        {
            { Stage: "active" } => Downloaded,
            { } progress => Select($"Документы: {StateText(progress.Stage)} {progress.Completed}/{progress.Total}",
                                   $"Documents: {StateText(progress.Stage)} {progress.Completed}/{progress.Total}"),
            null => state.SessionStatus == "CLOSED" ? NoSession : AwaitingConfirmation,
        };
        if (state.LastError is not { } error) return documents;
        var message = ErrorText(error.Code);
        return Select($"{documents}\nОшибка: {message}", $"{documents}\nError: {message}");
    }

    private static string EnrollmentText(string value) => value switch
    {
        "confirmed" => Select("подтверждена", "confirmed"),
        "revoked" => Select("отозвана", "revoked"),
        _ => Select("ожидается привязка администратором", "waiting for administrator enrollment"),
    };

    private static string StateText(string value) => value switch
    {
        "CLOSED" => Select("Свободен", "Available"),
        "AUTHORIZED" or "PREPARING" => Select("Готовится", "Preparing"),
        "WINDOWS_PROFILE_READY" => Select("Профиль подготовлен", "Profile ready"),
        "SYNCING_IN" or "sync_in" => Select("Загружаются документы", "Downloading documents"),
        "awaiting_windows_logon" => Select("Ожидается вход Windows", "Waiting for Windows sign-in"),
        "ACTIVE" => Select("Ученик работает", "Student working"),
        "ENDING" => Select("Завершается", "Ending"),
        "SYNCING_OUT" or "sync_out" => Select("Сохраняются документы", "Saving documents"),
        "STORAGE_CONFIRMED" => Select("Сохранение подтверждено", "Save confirmed"),
        "CLEANUP" => Select("Очистка временного профиля", "Cleaning up temporary profile"),
        "SYNC_PENDING" or "RECOVERY_REQUIRED" or "FAILED" => Select("Требуется восстановление", "Recovery required"),
        _ => Select("Ожидание", "Waiting"),
    };

    internal static string ErrorText(string value) => value switch
    {
        "forbidden" =>
            Select("Недостаточно прав. Обратитесь к администратору компьютера.", "Insufficient permissions. Contact the computer administrator."),
        "busy" => Select("Агент занят. Повторите действие через несколько секунд.", "Agent busy. Try again in a few seconds."),
        "session_mismatch" => Select("Сессия уже изменилась. Обновите состояние.", "Session changed. Refresh the status."),
        "session_not_active" => Select("Сессия не готова к завершению.", "The session is not ready to end."),
        "enrollment_revoked" or "device_revoked" =>
            Select("Регистрация отозвана. Обратитесь к администратору компьютера.", "Enrollment revoked. Contact the computer administrator."),
        "invalid_code" or "enrollment_invalid" or "invalid_enrollment" or "enrollment_expired" =>
            Select("Проверьте одноразовый код регистрации.", "Check the one-time enrollment code."),
        "enrollment_blocked" =>
            Select("Регистрация заблокирована текущей сессией или несохранёнными документами.", "A session or unsaved documents prevent enrollment."),
        "network_error" =>
            Select("Нет связи с сервером. Документы остаются на компьютере.", "Server unavailable. Documents remain on this PC."),
        "version_conflict" =>
            Select("Есть другая версия файла. Обратитесь к преподавателю.", "File versions conflict. Contact your teacher."),
        "integrity_error" =>
            Select("Проверка документов не пройдена. Требуется восстановление.", "Document verification failed. Recovery required."),
        "local_io_error" => Select("Ошибка чтения или записи на диске.", "Cannot read or write local files."),
        "local_access_error" => Select("Нет доступа к локальным файлам.", "Access to local files denied."),
        _ =>
            Select("Нет подтверждения. Обновите статус или обратитесь к преподавателю.", "Action not confirmed. Refresh the status or contact your teacher."),
    };
}
