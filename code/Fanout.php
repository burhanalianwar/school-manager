<?php

namespace App\Notifications;

use App\Jobs\SendBulkNotification;
use App\Models\User;
use App\Notifications\Channels\PushChannel;
use App\Push\PushSender;
use DateTimeInterface;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Sends a notification (bell entry + phone push) to many people quickly.
 *
 * - Up to SMALL people (a chat message, an absence alert, a leave decision): bell rows are
 *   written now with one INSERT and the phones are sent to right after the response.
 * - More (a notice to the whole school, vouchers, results): ONE SendBulkNotification job on the
 *   "notifications" queue carrying the user ids; the page returns at once.
 *
 * Each person's own choices are respected through the notification's via() (NotificationPreferences).
 * Rows look exactly like those of Laravel's database channel. Their ids come from the event and
 * the person, so sending the same event again never doubles anyone's bell entry or push.
 * Chat keeps one bell entry per unread conversation (count + latest preview), but every message
 * still reaches the phone.
 */
class Fanout
{
    public const SMALL = 50;

    public const CHUNK = 500;

    /** Namespace for the bell rows' name-based (v5) uuids. */
    protected const UUID_NAMESPACE = '6f1d2c8e-5a4b-4f7e-9c3d-2b1a0e9f8d7c';

    /**
     * What the deliveries so far did (the load test prints this).
     *
     * @var array{users: int, rows: int, merged: int, skipped: int, pushes: int, db_ms: float, push_ms: float}
     */
    public array $stats = ['users' => 0, 'rows' => 0, 'merged' => 0, 'skipped' => 0, 'pushes' => 0, 'db_ms' => 0.0, 'push_ms' => 0.0];

    /**
     * @param  iterable<int, User|int>  $users  people (or their ids) to tell; already filtered to who should hear about it
     * @param  string|null  $eventKey  identifies "the same thing" (see eventKey()); random when null
     * @return int how many people it went to
     */
    public static function send(iterable $users, Notification $notification, ?string $eventKey = null): int
    {
        $ids = collect($users)->map(fn ($u) => $u instanceof User ? (int) $u->id : (int) $u)->filter()->unique()->values()->all();
        if ($ids === []) {
            return 0;
        }
        $eventId = $eventKey ?? (string) Str::uuid();
        if (count($ids) <= self::SMALL) {
            app(self::class)->deliver($ids, $notification, $eventId);
        } else {
            SendBulkNotification::dispatch($notification, $ids, $eventId);
        }

        return count($ids);
    }

    /**
     * A stable key for "this notification about this thing", e.g. the notice with id 5.
     *
     * @param  array<string, int|string>  $match
     */
    public static function eventKey(string $class, array $match): string
    {
        ksort($match);

        return $class.':'.json_encode($match);
    }

    /** The bell row id for this person and event: the same every time. */
    public static function rowId(string $eventId, int $userId): string
    {
        return Uuid::uuid5(self::UUID_NAMESPACE, $eventId.'|'.$userId)->toString();
    }

    /**
     * Can this person open what the notification leads to? Parents only while the parent portal is
     * on, and nobody hears about messages while Messages is switched off: a bell entry or push that
     * opens a "403" page is worse than none. Checked here, for every notification, so no caller can
     * forget it (and a bulk job that runs after the portal was switched off sends nothing to parents).
     */
    public static function canOpen(User $user, Notification $notification): bool
    {
        if (($notification instanceof NewChatMessage || $notification instanceof ClassMessageSent) && ! module_enabled('chat')) {
            return false;
        }

        if (! $user->is_active) {
            return false;
        }

        return $user->family_id === null || Recipients::portalOn();
    }

    /**
     * Bell rows (one INSERT) and push messages for these people.
     *
     * @param  list<int>  $userIds
     * @param  bool  $pushNow  send the pushes before returning (inside the bulk job)
     */
    public function deliver(array $userIds, Notification $notification, string $eventId, bool $pushNow = false): void
    {
        $started = hrtime(true);
        $all = User::query()->whereIn('id', $userIds)->with('roles')->get();
        $users = $all->filter(fn (User $u) => static::canOpen($u, $notification))->values();
        $this->stats['skipped'] += $all->count() - $users->count();
        $perRecipient = $notification instanceof PerRecipient ? $notification->forRecipients($users) : null;
        $rowIds = $users->mapWithKeys(fn (User $u) => [$u->id => self::rowId($notification instanceof KeyedPerRecipient ? $notification->eventKeyFor($u->id) : $eventId, $u->id)])->all();
        $done = $rowIds === [] ? [] : array_flip(DB::table('notifications')->whereIn('id', array_values($rowIds))->pluck('id')->all());
        $morph = (new User)->getMorphClass();
        $now = now();

        $rows = [];
        $chat = [];
        $messages = [];
        foreach ($users as $user) {
            $n = $perRecipient === null ? $notification : ($perRecipient[$user->id] ?? null);
            if ($n === null || isset($done[$rowIds[$user->id]]) || ! method_exists($n, 'via')) {
                $this->stats['skipped']++;

                continue;
            }
            $via = (array) $n->via($user);
            $push = in_array(PushChannel::class, $via, true) && method_exists($n, 'toPush') ? $n->toPush($user) : null;
            if (in_array('database', $via, true)) {
                $data = method_exists($n, 'toDatabase') ? $n->toDatabase($user) : (method_exists($n, 'toArray') ? $n->toArray($user) : []);
                if ($n instanceof NewChatMessage) {
                    $chat[$user->id] = ['notification' => $n, 'data' => $data, 'push' => $push];

                    continue;
                }
                $rows[] = $this->row($rowIds[$user->id], get_class($n), $morph, $user->id, $data, $now);
            }
            if (is_array($push)) {
                $messages[] = ['user_id' => $user->id, 'payload' => $push];
            }
        }
        if ($chat !== []) {
            $conversationId = reset($chat)['notification']->conversation->id;
            $chatMessages = Cache::lock('chat-bell:'.$conversationId, 10)->block(5, function () use ($chat, $rowIds, $eventId, $morph, $now) {
                [$chatRows, $chatMessages] = $this->mergeChat($chat, $rowIds, $eventId, $morph, $now);
                if ($chatRows !== []) {
                    DB::table('notifications')->insertOrIgnore($chatRows);
                    $this->stats['rows'] += count($chatRows);
                }

                return $chatMessages;
            });
            $messages = array_merge($messages, $chatMessages);
        }
        if ($rows !== []) {
            DB::table('notifications')->insertOrIgnore($rows);
        }
        $this->stats['users'] += count($userIds);
        $this->stats['rows'] += count($rows);
        $this->stats['db_ms'] += (hrtime(true) - $started) / 1e6;

        if ($messages !== []) {
            $pushStarted = hrtime(true);
            app(PushSender::class)->send($messages, $pushNow);
            $this->stats['pushes'] += count($messages);
            $this->stats['push_ms'] += (hrtime(true) - $pushStarted) / 1e6;
        }
    }

    /**
     * Chat: while a person has an unread bell entry for the conversation, add to it instead of a
     * new row. Remembers the event on the entry so the same message is never counted twice.
     *
     * @param  array<int, array{notification: NewChatMessage, data: array<string, mixed>, push: mixed}>  $chat
     * @param  array<int, string>  $rowIds
     * @return array{0: list<array<string, mixed>>, 1: list<array{user_id: int, payload: array<string, mixed>}>}
     */
    protected function mergeChat(array $chat, array $rowIds, string $eventId, string $morph, DateTimeInterface $now): array
    {
        $open = [];
        $existing = DB::table('notifications')->where('type', NewChatMessage::class)->where('notifiable_type', $morph)
            ->whereIn('notifiable_id', array_keys($chat))->whereNull('read_at')->orderByDesc('created_at')->get(['id', 'notifiable_id', 'data']);
        foreach ($existing as $row) {
            $data = json_decode((string) $row->data, true);
            if (is_array($data)) {
                $open[$row->notifiable_id.':'.($data['conversation_id'] ?? '')] ??= ['id' => $row->id, 'data' => $data];
            }
        }

        $rows = [];
        $messages = [];
        foreach ($chat as $userId => $entry) {
            $current = $open[$userId.':'.$entry['notification']->conversation->id] ?? null;
            if ($current === null) {
                $rows[] = $this->row($rowIds[$userId], NewChatMessage::class, $morph, $userId, $entry['data'], $now);
            } elseif (($current['data']['event'] ?? null) === $eventId) {
                $this->stats['skipped']++;

                continue; // this very message was already counted (a job run again)
            } else {
                $data = $current['data'];
                $data['count'] = (int) ($data['count'] ?? 1) + 1;
                $data['preview'] = $entry['data']['preview'] ?? null;
                $data['event'] = $eventId;
                DB::table('notifications')->where('id', $current['id'])->update(['data' => json_encode($data), 'created_at' => $now, 'updated_at' => $now]);
                $this->stats['merged']++;
            }
            if (is_array($entry['push'])) {
                $messages[] = ['user_id' => $userId, 'payload' => $entry['push']];
            }
        }

        return [$rows, $messages];
    }

    /**
     * The same row Laravel's database channel writes.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function row(string $id, string $type, string $morph, int $userId, array $data, DateTimeInterface $now): array
    {
        return ['id' => $id, 'type' => $type, 'notifiable_type' => $morph, 'notifiable_id' => $userId,
            'data' => json_encode($data), 'read_at' => null, 'created_at' => $now, 'updated_at' => $now];
    }
}
