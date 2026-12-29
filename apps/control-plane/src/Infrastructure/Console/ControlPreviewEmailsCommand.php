<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Console;

use ControlPlane\Infrastructure\Outbox\ControlEmailLayout;
use ControlPlane\Infrastructure\Outbox\EmailTransport;
use ControlPlane\Infrastructure\Outbox\InvitationEmailProcessor;
use ControlPlane\Infrastructure\Outbox\VerificationEmailProcessor;
use ControlPlane\Infrastructure\Outbox\RefundReviewEmailProcessor;
use ControlPlane\Infrastructure\Outbox\SecurityEmailProcessor;
use ControlPlane\Privacy\ControlEmailPurpose;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(
    name: 'control:preview-emails',
    description: 'Renders and sends every Commercial email template to the configured SMTP sink.',
)]
final class ControlPreviewEmailsCommand extends Command
{
    public function __construct(
        private readonly EmailTransport $transport,
        private readonly string $messageIdDomain,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('locale', null, InputOption::VALUE_REQUIRED, 'Preview language (en, ru or all).', 'en');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'Preview recipient address.', 'preview@platform.test');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $to = $input->getOption('to');
        if (!is_string($to) || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $output->writeln('<error>--to must be a valid email address.</error>');
            return Command::INVALID;
        }

        $locale = $input->getOption('locale');
        if (!in_array($locale, ['en', 'ru', 'all'], true)) {
            $output->writeln('<error>--locale must be en, ru or all.</error>');
            return Command::INVALID;
        }

        $sent = 0;
        $failed = 0;
        foreach ($this->messages($locale) as [$language, $subject, $text, $body, $purpose, $categories]) {
            try {
                $this->transport->send(
                    $to,
                    $subject,
                    $text,
                    ControlEmailLayout::render($subject, $body, $language),
                    'preview-' . Uuid::v7()->toRfc4122() . '@' . $this->messageIdDomain,
                    $purpose,
                    $categories,
                );
                ++$sent;
            } catch (\Throwable) {
                ++$failed;
                $output->writeln(sprintf('<error>%s: delivery failed</error>', $subject));
            }
        }

        $output->writeln(sprintf('Sent %d preview email(s), %d failed.', $sent, $failed));
        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /** @return iterable<array{string, string, string, string, string, list<string>}> */
    private function messages(string $selection): iterable
    {
        $verifyUrl = 'https://app.platform.test/verify-email?token=preview';
        $inviteUrl = 'https://app.platform.test/invitation#token=preview';
        $resetUrl = 'https://app.platform.test/reset-password?token=preview';

        foreach ($selection === 'all' ? ['en', 'ru'] : [$selection] as $locale) {
            yield [
                $locale,
                ...VerificationEmailProcessor::content($locale, $verifyUrl),
                ...ControlEmailPurpose::Verification->transfer(),
            ];
            yield [
                $locale,
                ...InvitationEmailProcessor::content($locale, $inviteUrl, 'Acme Demo', 'admin', new \DateTimeImmutable('+7 days')),
                ...ControlEmailPurpose::Invitation->transfer(),
            ];
            foreach (SecurityEmailProcessor::PURPOSES as $event => $purpose) {
                yield [
                    $locale,
                    ...SecurityEmailProcessor::content($event, $locale, $resetUrl),
                    ...$purpose->transfer(),
                ];
            }
        }
        // The operator notice contains both languages in one message.
        yield ['en', ...RefundReviewEmailProcessor::content(), ...ControlEmailPurpose::RefundReview->transfer()];
    }
}
