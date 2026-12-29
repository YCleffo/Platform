<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Core\Internationalization\Application\LocaleNormalizer;
use App\Core\Internationalization\Application\SupportedLocales;
use App\Core\Internationalization\Application\TranslationService;
use App\Notifications\Application\NotificationContent;
use App\Notifications\Application\NotificationTypeRegistry;
use PHPUnit\Framework\TestCase;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\IntlMessageFormatter;
use Yiisoft\Translator\Message\Php\MessageSource;
use Yiisoft\Translator\Translator;

final class NotificationContentTest extends TestCase
{
    private function content(): NotificationContent
    {
        $formatter = new IntlMessageFormatter();
        $translator = new Translator('en-US', 'en-US', defaultMessageFormatter: $formatter);
        $translator->addCategorySources(new CategorySource(
            'app',
            new MessageSource(dirname(__DIR__, 3) . '/resources/messages'),
            $formatter,
        ));
        return new NotificationContent(new TranslationService(
            $translator,
            new SupportedLocales(new LocaleNormalizer(), ['en-US', 'ru-RU'], 'en-US'),
        ));
    }

    public function testEveryProductKindHasTranslatedHeadingsAndNoMachineCodes(): void
    {
        $content = $this->content();
        foreach (array_keys(NotificationTypeRegistry::KINDS) as $kind) {
            if (in_array($kind, ['message', 'system', 'fixture'], true)) {
                continue;
            }
            $english = $content->format($kind, 'Algebra', 'raw-code', 'en-US', []);
            $russian = $content->format($kind, 'Algebra', 'raw-code', 'ru-RU', []);
            self::assertNotSame($english['title'], $russian['title'], $kind);
            self::assertMatchesRegularExpression('/[А-Яа-я]/u', $russian['title'], $kind);
            self::assertStringNotContainsString('notifications.email.', $english['title']);
            self::assertStringNotContainsString('raw-code', $russian['body']);
        }
    }

    public function testSecurityAndFamilyPreviewsNeverUseRawDetailsAndChatPreservesUserContent(): void
    {
        $content = $this->content();
        foreach (['parent_homework_recipient_added', 'auth.password.changed', 'auth.unknown'] as $kind) {
            $preview = $content->format($kind, 'Private', 'raw text', 'ru-RU', ['secret' => 'private']);
            self::assertMatchesRegularExpression('/[А-Яа-я]/u', $preview['title']);
            self::assertSame('', $preview['body']);
        }
        self::assertSame(['title' => 'Class', 'body' => 'Text'], $content->format('message', 'Class', 'Text', 'ru', []));
        self::assertSame('Password changed', $content->format('auth.password.changed', '', '', '', [])['title']);
        self::assertSame('Пропущенный звонок — Class', $content->summary('chat_call_missed', 'Class', 'ru-RU'));
        self::assertSame('Missed call', $content->summary('chat_call_missed', '', 'en-US'));
        self::assertSame('Уведомление', $content->summary('message', '', 'ru-RU'));
        self::assertSame('Password changed', $content->summary('auth.password.changed', 'private', 'en-US'));
        self::assertSame('Ученику назначено домашнее задание', $content->summary('parent_homework_recipient_added', 'private', 'ru-RU'));
    }

    public function testNamesAndAmountsArePreservedAndNoExtraDataReachesEmail(): void
    {
        $content = $this->content();
        $assigned = $content->format('activity_assigned', 'Algebra', 'New activity assigned to you.', 'ru', []);
        $revoked = $content->format('activity_assignment_revoked', 'Activity assignment revoked', '', 'ru', []);
        self::assertSame(['title' => 'Назначение активности отозвано', 'body' => ''], $revoked);
        self::assertSame('Algebra', $assigned['body']);
        $graded = $content->format('activity_submitted', 'Algebra', 'Scored', 'ru-RU', ['score' => 6, 'maxScore' => 9]);
        self::assertSame("Algebra\nРезультат 6 из 9.", $graded['body']);
        $pending = $content->format('activity_submitted', 'Quiz', 'Pending', 'ru-RU', [
            'score' => 6, 'maxScore' => 9, 'requiresManualReview' => true,
        ]);
        self::assertSame("Quiz\nОтветы требуют проверки преподавателя.", $pending['body']);
        $billing = $content->format('billing.payment.succeeded', 'Payment succeeded', 'Paid', 'ru-RU', [
            'amount_minor' => 5, 'currency' => 'RUB', 'secret' => 'sensitive',
        ]);
        self::assertStringContainsString('0.05 RUB', $billing['body']);
        self::assertStringNotContainsString('sensitive', $billing['body']);
        $renewed = $content->format('billing.subscription.renewed', '', '', 'en-US', ['current_period_end' => '2027-04-01T00:00:00Z']);
        self::assertStringContainsString('2027-04-01', $renewed['body']);
        self::assertSame(['title' => 'Title', 'body' => 'Text'], $content->format('system', 'Title', 'Text', 'ru-RU', []));
    }
}
