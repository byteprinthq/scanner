<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A mail about finds, in the language of the person. */
final class Letter extends Notification
{
    /** @param list<array{server: string, rule: string, level: string, path: string|null, name: string|null}> $finds */
    public function __construct(private readonly bool $owner, private readonly array $finds, private readonly int $more, private readonly string $link) {}

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $say = fn (string $key, array $names = []): string => (string) trans("ext-scanner::mail.$key", $names);
        $servers = array_values(array_unique(array_column($this->finds, 'server')));
        $subject = count($servers) === 1 ? $say('subject', ['server' => $servers[0]]) : $say('subject_many', ['count' => count($servers)]);
        $mail = (new MailMessage)->subject((string) $subject)->greeting((string) $subject)->line($say($this->owner ? 'owner' : 'person'));
        foreach ($this->finds as $find) {
            $what = $find['rule'] === 'own' ? (string) $find['name'] : (string) trans("ext-scanner::ui.rules.{$find['rule']}.name");
            $line = (count($servers) > 1 ? $find['server'].': ' : '').$what.($find['path'] === null ? '' : ': '.$find['path']).' ('.trans("ext-scanner::ui.levels.{$find['level']}").')';
            $mail->line($line);
        }
        if ($this->more > 0) {
            $mail->line($say('more', ['count' => $this->more]));
        }

        return $mail->line($say('nothing_done'))->action($say('open'), $this->link);
    }
}
