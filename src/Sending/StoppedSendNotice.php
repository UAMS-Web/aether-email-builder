<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Sending;

use Closure;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Statamic\Auth\User;
use Statamic\Facades\User as Users;
use Throwable;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Mail\StoppedSendMail;
use UAMSWeb\Aether\EmailBuilder\Mail\UncertainSendMail;

/**
 * Emails the person who scheduled a send when it is stopped at its time, or may have gone out
 * unconfirmed, since nobody is watching by then.
 *
 * The email is queued, so a slow mail server cannot hold up the send's own job. No failure here
 * reaches that job, so none changes the send's outcome.
 */
final readonly class StoppedSendNotice
{
    /**
     * The notice.
     *
     * @param  SendStore  $store  Where the send is kept.
     */
    public function __construct(private SendStore $store) {}

    /**
     * Tell whoever scheduled a send that it was stopped. A send that had no time set is left alone.
     *
     * @param  string  $sendId  The frozen send's identifier.
     * @param  list<string>  $reasons  Why it was stopped.
     */
    public function stopped(string $sendId, array $reasons): void
    {
        $this->tell($sendId, 'was stopped', static fn (string $title): Mailable => new StoppedSendMail($title, $reasons));
    }

    /**
     * Tell whoever scheduled a send that it may have gone out, once for each send. A send that had no time set is left alone.
     *
     * A queue can fail a job it takes for dead while that job still runs and ends the same way, so
     * two runs can both ask for this email.
     *
     * @param  string  $sendId  The frozen send's identifier.
     * @param  string|null  $service  The sending service's name, or null for the configured one's.
     */
    public function uncertain(string $sendId, ?string $service = null): void
    {
        $this->tell(
            $sendId,
            'may have gone out',
            static function (string $title) use ($sendId, $service): ?Mailable {
                $mail = new UncertainSendMail($title, $service ?? app(CampaignDispatcher::class)->service());

                return Cache::add('aether-email-builder:uncertain:'.$sendId, true, now()->addWeek()) ? $mail : null;
            },
        );
    }

    /**
     * Email whoever scheduled a send, if it had a time set.
     *
     * @param  string  $sendId  The frozen send's identifier.
     * @param  string  $what  What became of the send, for the log.
     * @param  Closure(string): ?Mailable  $mail  The email, given the campaign's title, or null for none.
     */
    private function tell(string $sendId, string $what, Closure $mail): void
    {
        try {
            $scheduled = $this->store->scheduledBy($sendId);
            if ($scheduled === null) {
                return;
            }

            $user = Users::find($scheduled['user']);
            $email = $user instanceof User ? $user->email() : null;
            if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                Log::warning("Nobody was told that a scheduled campaign send {$what}: the user who scheduled it has no email address.", ['send_record' => $sendId]);

                return;
            }

            $message = $mail($scheduled['title']);
            if ($message instanceof Mailable) {
                Mail::to($email)->queue($message);
            }
        } catch (Throwable $throwable) {
            Log::error("The email saying that a scheduled campaign send {$what} could not be sent.", ['send_record' => $sendId, 'exception' => $throwable]);
        }
    }
}
