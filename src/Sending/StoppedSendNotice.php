<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Sending;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Statamic\Auth\User;
use Statamic\Facades\User as Users;
use Throwable;
use UAMSWeb\Aether\EmailBuilder\Mail\StoppedSendMail;

/**
 * Emails the person who scheduled a send when it is stopped at its time, since nobody is watching by then.
 *
 * The email is queued, so a slow mail server cannot hold up the send's own job. No failure here
 * reaches that job: the send's outcome is already recorded, and stays as it is.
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
        try {
            $scheduled = $this->store->scheduledBy($sendId);
            if ($scheduled === null) {
                return;
            }

            $user = Users::find($scheduled['user']);
            $email = $user instanceof User ? $user->email() : null;
            if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                Log::warning('Nobody was told that a scheduled campaign send was stopped: the user who scheduled it has no email address.', ['send_record' => $sendId]);

                return;
            }

            Mail::to($email)->queue(new StoppedSendMail($scheduled['title'], $reasons));
        } catch (Throwable $throwable) {
            Log::error('The email saying that a scheduled campaign send was stopped could not be sent.', ['send_record' => $sendId, 'exception' => $throwable]);
        }
    }
}
