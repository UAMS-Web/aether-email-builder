<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTag;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;

/**
 * Creates and sends, or schedules, a campaign through Sendy's `/api/campaigns/create.php`, to Sendy lists.
 *
 * Sendy holds the subscribers and fills each recipient's values, so the app never sees an
 * address. A merge tag the host maps to a Sendy field becomes Sendy's own tag for that field,
 * `[Field,fallback=...]`; any other tag is the same for every recipient and is filled once,
 * from the record's shared values or the tag's fallback. Sendy writes the unsubscribe link
 * into `[unsubscribe]` and the unsubscribe headers itself; its API sets no header.
 *
 * @see https://sendy.co/api
 */
final readonly class SendyDispatcher implements CampaignDispatcher
{
    /**
     * Sendy's answers that refuse a send before creating anything.
     *
     * @var list<string>
     */
    public const array REFUSED_ANSWERS = [
        'No data passed',
        'API key not passed',
        'Invalid API key',
        'From name not passed',
        'From email not passed',
        'Reply to email not passed',
        'Subject not passed',
        'HTML not passed',
        'List or segment ID(s) not passed',
        'One or more list IDs are invalid',
        'One or more segment IDs are invalid',
        'List or segment IDs does not belong to a single brand',
        'Brand ID not passed',
        'Unable to create campaign',
    ];

    /**
     * The dispatcher.
     *
     * @param  Factory  $http  The HTTP client factory.
     * @param  string  $url  The Sendy installation's base address, without a trailing slash.
     * @param  string  $apiKey  The Sendy API key.
     * @param  MergeTagRegistry  $tags  The registered merge tags.
     * @param  array<string, string>  $mergeFields  The Sendy field each per-recipient merge tag reads, by tag handle, such as `['first_name' => 'FirstName']`.
     * @param  string  $timezone  The timezone a scheduled time is given to Sendy in.
     */
    public function __construct(
        private Factory $http,
        private string $url,
        private string $apiKey,
        private MergeTagRegistry $tags,
        private array $mergeFields = [],
        private string $timezone = 'UTC',
    ) {}

    #[\Override]
    public function service(): string
    {
        return 'Sendy';
    }

    #[\Override]
    public function dispatch(SendRecord $record): DispatchResult
    {
        // Refuse a send Sendy cannot be asked to take
        if ($this->url === '' || $this->apiKey === '') {
            throw DispatchFailed::refused($this->service(), $record->id, 'no Sendy address or API key is configured.');
        }

        if ($record->isOneOff()) {
            throw DispatchFailed::refused($this->service(), $record->id, 'Sendy sends to its lists, and this is a one-off send to its own recipients; the mailer dispatcher sends those.');
        }

        $reference = "{$record->title} [send {$record->id}]";
        $form = [
            'api_key' => $this->apiKey,
            'from_name' => $record->sender->name,
            'from_email' => $record->sender->email,
            'reply_to' => $record->sender->replyTo,
            'title' => $reference,
            'subject' => $this->personalize($record, $record->message->subject, 'line'),
            'plain_text' => $this->personalize($record, $record->message->text, 'text'),
            'html_text' => $this->personalize($record, $record->message->html->html, 'html'),
            'list_ids' => implode(',', array_map(trim(...), $record->listIds)),
            'track_opens' => $record->tracking === Tracking::PerRecipient ? '1' : '2',
            'track_clicks' => $record->tracking === Tracking::PerRecipient ? '1' : '2',
            'send_campaign' => '1',
        ];

        // Schedule it, on Sendy's five-minute marks, in the configured timezone
        if ($record->sendAt instanceof \DateTimeImmutable) {
            $at = $record->sendAt->setTimezone(new DateTimeZone($this->timezone));
            if ((int) $at->format('i') % 5 !== 0 || (int) $at->format('s') !== 0) {
                throw DispatchFailed::refused($this->service(), $record->id, 'Sendy schedules a send only on a five-minute mark, such as 6:05pm.');
            }

            $form['schedule_date_time'] = $at->format('F j, Y g:ia');
            $form['schedule_timezone'] = $this->timezone;
        }

        // Ask Sendy; a request that may have reached it without an answer is uncertain
        try {
            $response = $this->http->asForm()->timeout(30)->post($this->url.'/api/campaigns/create.php', $form);
        } catch (ConnectionException $connectionException) {
            throw DispatchFailed::uncertain($this->service(), $record->id, 'Sendy did not answer: '.$connectionException->getMessage(), $connectionException);
        }

        if ($response->serverError()) {
            throw DispatchFailed::uncertain($this->service(), $record->id, "Sendy answered HTTP {$response->status()}.");
        }

        if (! $response->successful()) {
            throw DispatchFailed::refused($this->service(), $record->id, "Sendy answered HTTP {$response->status()}.");
        }

        $answer = trim($response->body());

        return match (true) {
            $answer === 'Campaign created and now sending' => new DispatchResult($this->service(), $reference, DispatchState::Sent),
            $answer === 'Campaign scheduled' => new DispatchResult($this->service(), $reference, DispatchState::Scheduled),
            $answer === 'Campaign created' => throw DispatchFailed::refused($this->service(), $record->id, "Sendy created the campaign '{$reference}' as a draft and did not send it."),
            in_array($answer, self::REFUSED_ANSWERS, true) => throw DispatchFailed::refused($this->service(), $record->id, $answer),
            default => throw DispatchFailed::uncertain($this->service(), $record->id, $answer === '' ? 'Sendy gave an empty answer.' : $answer),
        };
    }

    /**
     * Replace each merge placeholder in one part with Sendy's tag for its field, or with its one shared value.
     *
     * @param  SendRecord  $record  The send.
     * @param  string  $text  The part.
     * @param  'line'|'text'|'html'  $kind  The part's kind: a one-line header, plain text, or HTML, whose values are escaped.
     *
     * @throws DispatchFailed When the part uses a merge tag that is no longer registered.
     */
    private function personalize(SendRecord $record, string $text, string $kind): string
    {
        $replaced = preg_replace_callback(MergeTagRegistry::PLACEHOLDER, function (array $match) use ($record, $kind): string {
            $tag = $this->tags->find($match[1]);
            if (! $tag instanceof MergeTag) {
                throw DispatchFailed::refused($this->service(), $record->id, "the campaign uses the merge tag '{{ {$match[1]} }}', which is no longer registered.");
            }

            $field = $this->mergeFields[$tag->handle] ?? null;
            $value = is_string($field) && $field !== ''
                ? '['.self::bare($field).',fallback='.self::bare($tag->fallback).']'
                : ($record->sharedValues[$tag->handle] ?? $tag->fallback);

            return match ($kind) {
                'line' => trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)),
                'html' => e($value),
                'text' => $value,
            };
        }, $text);

        return $replaced ?? throw DispatchFailed::refused($this->service(), $record->id, 'a part of the message is not valid UTF-8.');
    }

    /**
     * A value written inside Sendy's tag, without the brackets and comma that end it or the line breaks that split it.
     *
     * @param  string  $value  The field name or fallback.
     */
    private static function bare(string $value): string
    {
        return trim((string) preg_replace('/[\[\],\x00-\x1F\x7F]+/u', ' ', $value));
    }
}
