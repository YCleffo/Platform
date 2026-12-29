<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** Only public messages belong on the wire. Exception and provider text stay private. */
final class ApiErrorResponse
{
    /** @param array<string, string|list<string>> $headers */
    public static function create(
        Request $request,
        int $status,
        string $code,
        ?string $messageKey = null,
        array $headers = [],
    ): JsonResponse {
        $locale = ApiRequest::locale($request);
        [$ru, $en] = match ($messageKey ?? $code) {
            'rate_limited' => ['Слишком много запросов. Повторите позже.', 'Too many requests.'],
            'resource_not_found' => ['Запрошенный ресурс не найден.', 'The requested resource was not found.'],
            'method_not_allowed' => ['Этот метод HTTP не поддерживается.', 'The HTTP method is not allowed.'],
            'http_error' => ['Не удалось выполнить HTTP-запрос.', 'The HTTP request could not be completed.'],
            'conflict' => ['Запрос конфликтует с существующими данными.', 'The requested resource conflicts with existing data.'],
            'invalid_json' => ['Тело запроса содержит некорректный JSON.', 'The request body is not valid JSON.'],
            'validation_failed' => ['Проверьте данные запроса.', 'The request data is invalid.'],
            'json_required' => ['Требуется тело запроса в формате JSON.', 'A JSON body is required.'],
            'request_too_large' => ['Слишком большой объём данных в запросе.', 'The request body is too large.'],
            'operation_rejected' => ['Эта операция недоступна.', 'The requested operation is not allowed.'],
            'payment_provider' => ['Не удалось выполнить запрос к платёжному провайдеру.', 'The payment provider request could not be completed.'],
            'authentication_required', 'invalid_access_token' => ['Требуется вход в систему.', 'Authentication is required.'],
            'invalid_credentials' => ['Неверные учётные данные.', 'Invalid credentials.'],
            'current_password_invalid' => ['Неверный текущий пароль.', 'The current password is incorrect.'],
            'password_reset_invalid' => ['Ссылка для сброса пароля недействительна.', 'The password reset link is invalid.'],
            'invalid_refresh_token', 'refresh_invalid', 'refresh_reused', 'refresh_revoked', 'refresh_expired' =>
                ['Токен обновления недействителен или больше не доступен.', 'Refresh token is invalid or no longer usable.'],
            'invalid_grant' => ['Не удалось подтвердить вход в рабочее пространство.', 'Workspace login proof is invalid.'],
            'session_inactive' => ['Сеанс рабочего пространства неактивен.', 'Workspace session is inactive.'],
            'session_not_found' => ['Сеанс не найден.', 'Session not found.'],
            'browser_session_changed' => ['Сеанс в браузере изменился.', 'The browser session has changed.'],
            'recent_authentication_required' => ['Подтвердите вход ещё раз.', 'Sign in again to continue.'],
            'email_unavailable' => ['Не удалось зарегистрировать этот адрес.', 'The email cannot be registered.'],
            'verification_invalid', 'verification_expired', 'verification_used' =>
                ['Ссылка подтверждения недействительна, просрочена или уже использована.', 'Verification token is invalid, expired, or already used.'],
            'email_verification_required' => ['Подтвердите почту перед ответом на приглашение.', 'Verify your email address before responding to the invitation.'],
            'invitation_email_mismatch' => ['Приглашение отправлено на другой адрес.', 'This invitation belongs to a different email address.'],
            'invitation_expired' => ['Срок действия приглашения истёк.', 'This invitation has expired.'],
            'invitation_not_available' => ['Приглашение больше недоступно.', 'This invitation is no longer available.'],
            'invitation_account_unavailable' => ['Коммерческий аккаунт недоступен.', 'This commercial account is not available.'],
            'passkey_not_found' => ['Ключ доступа не найден.', 'Passkey not found.'],
            'passkey_exists' => ['Ключ доступа уже зарегистрирован.', 'Passkey already registered.'],
            'passkey_invalid' => ['Не удалось проверить ключ доступа.', 'Could not verify the passkey.'],
            'passkey_unavailable' => ['Ключи доступа сейчас недоступны.', 'Passkeys are currently unavailable.'],
            'mfa_challenge_invalid' => ['Начните двухфакторную проверку заново.', 'Start the two-factor check again.'],
            'mfa_code_invalid', 'totp_code_invalid', 'totp_code_replayed' =>
                ['Неверный или уже использованный код подтверждения.', 'The verification code is invalid or has already been used.'],
            'recent_mfa_required', 'mfa_method_required' => ['Подтвердите вход вторым фактором.', 'Verify your second factor to continue.'],
            'mfa_enrollment_required' => ['Настройте двухфакторную защиту.', 'Set up two-factor authentication.'],
            'mfa_not_enabled' => ['Двухфакторная защита не включена.', 'Two-factor authentication is disabled.'],
            'totp_factor_invalid', 'totp_setup_invalid' => ['Проверьте настройки приложения для кодов.', 'Check your authenticator app settings.'],
            'operator_authorization_required' => ['Требуются права оператора.', 'Operator authorization required.'],
            'service_credential_required' => ['Нужны действующие сервисные учётные данные.', 'A valid service credential is required.'],
            'scope_denied' => ['Для этой операции недостаточно сервисных полномочий.', 'The service credential lacks the required scope.'],
            'usage_scope_denied' => ['Недостаточно прав для записи потребления.', 'The credential cannot write usage.'],
            'invalid_report' => ['Не удалось принять данные о состоянии установки.', 'The deployment status report was rejected.'],
            'entitlements_unavailable' => ['Документ с правами установки недоступен.', 'The deployment entitlement document is unavailable.'],
            'invalid_cursor' => ['Проверьте курсор и размер страницы событий.', 'Check the event cursor and page size.'],
            'billing_recipient_unavailable' => ['Получатель уведомлений о платежах недоступен.', 'The billing notification recipient is unavailable.'],
            'deployment_not_allowed' => ['Установке запрещено передавать данные потребления.', 'The deployment cannot write usage.'],
            'idempotency_conflict' => ['Ключ идемпотентности уже использован для другого запроса.', 'The idempotency key was reused for a different request.'],
            'usage_rejected' => ['Изменение данных потребления отклонено.', 'The usage change was rejected.'],
            default => ['Не удалось выполнить запрос.', 'The request could not be completed.'],
        };
        $response = new JsonResponse(
            ['error' => ['code' => $code, 'message' => $locale === 'ru' ? $ru : $en]],
            $status,
            $headers,
        );
        $response->headers->set('Content-Language', $locale);
        $response->setVary('Accept-Language', false);

        return $response;
    }
}
