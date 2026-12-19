<?php

namespace App\Messaging;

use App\Models\Family;
use App\Models\Message;
use App\Models\MessageBatch;
use App\Models\Notice;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\Voucher;
use App\Services\Fees\DefaulterService;
use App\Support\CampusContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Prepares a batch of personal messages (one per parent) for the click-to-send queue.
 * Other modules register extra types with QueueBuilder::extend() (results, homework).
 */
class QueueBuilder
{
    /** @var array<string, Closure(array<string, mixed>, string): list<array<string, mixed>>> */
    protected static array $extra = [];

    public function __construct(protected ChannelManager $channels) {}

    /**
     * @param  Closure(array<string, mixed>, string): list<array<string, mixed>>  $builder  returns message rows
     */
    public static function extend(string $type, Closure $builder): void
    {
        static::$extra[$type] = $builder;
    }

    /**
     * The feature each message type belongs to; a type disappears when its feature is switched off.
     */
    public const FEATURE = [
        'absence' => 'attendance', 'late' => 'attendance', 'fee_reminder' => 'fees', 'voucher' => 'fees',
        'notice' => 'notices', 'homework' => 'homework', 'result' => 'exams', 'datesheet' => 'exams',
    ];

    /**
     * How long an earlier message to the same parent about the same thing blocks a new one:
     * 'today' for repeatable reminders, null for messages compared only inside the same queue,
     * anything else ('ever') for one-off messages (an absence, a voucher, a notice, an admission).
     */
    public const DUPLICATE_WINDOW = ['fee_reminder' => 'today', 'homework' => 'today', 'custom' => null];

    /** Statuses that count as "already prepared" for duplicate prevention. */
    public const ACTIVE_STATUSES = ['queued', 'opened', 'sent'];

    /**
     * @return list<string>
     */
    public static function types(bool $onlyEnabled = true): array
    {
        $all = array_unique(array_merge(['absence', 'late', 'fee_reminder', 'voucher', 'admission', 'notice', 'custom'], array_keys(static::$extra)));

        return array_values(array_filter($all, fn ($t) => ! $onlyEnabled || ! isset(self::FEATURE[$t]) || module_enabled(self::FEATURE[$t])));
    }

    /**
     * Build a queue. Nothing is sent here: each prepared message waits for a person to open it in
     * WhatsApp (click-to-send) unless an automatic provider channel is configured.
     *
     * Filters may include 'allow_duplicates' => true to re-prepare messages already prepared earlier.
     *
     * @param  array<string, mixed>  $filters
     */
    public function prepare(string $type, array $filters, string $locale, string $title): MessageBatch
    {
        $rows = match ($type) {
            'absence', 'late' => $this->attendance($type, $filters, $locale),
            'fee_reminder' => $this->feeReminders($filters, $locale),
            'voucher' => $this->vouchers($filters, $locale),
            'admission' => $this->admissions($filters, $locale),
            'notice' => $this->notice($filters, $locale),
            'custom' => $this->custom($filters, $locale),
            default => isset(static::$extra[$type]) ? (static::$extra[$type])($filters, $locale) : throw new InvalidArgumentException("Unknown message type {$type}"),
        };
        // Campus chosen in the top bar (or the campus a member of staff is locked to; a teacher with
        // classes in several campuses: those campuses; staff still waiting for a campus: none).
        $campuses = CampusContext::visibleIds();
        if ($campuses !== null) {
            $rows = $campuses === [] ? [] : static::inCampus($rows, $campuses);
            if (count($campuses) === 1) {
                $filters['campus_id'] = $campuses[0];
            } else {
                $filters['campus_ids'] = $campuses;
            }
        }

        $families = Family::query()->whereIn('id', array_filter(array_column($rows, 'family_id')))->get()->keyBy('id');
        $checkDuplicates = (bool) setting('whatsapp.prevent_duplicates', true) && empty($filters['allow_duplicates']);
        $earlier = $checkDuplicates ? $this->earlierMessages($type, $rows) : [];
        $footer = trim((string) setting('whatsapp.footer', ''));

        return DB::transaction(function () use ($type, $filters, $locale, $title, $rows, $families, $checkDuplicates, $earlier, $footer) {
            $batch = MessageBatch::query()->create(['type' => $type, 'title' => $title, 'filters' => $filters, 'locale' => $locale, 'total' => count($rows), 'created_by' => auth()->id()]);
            $channel = $this->channels->channel();
            $seen = [];
            foreach ($rows as $r) {
                $phone = $r['phone'] ?? null;
                $family = isset($r['family_id']) ? $families->get($r['family_id']) : null;
                $key = static::duplicateKey($r);
                $error = match (true) {
                    ! $phone => __('No mobile number on record'),
                    $family && ! $family->allowsWhatsApp() => $family->whatsapp_consent === false
                        ? __('Parent asked not to receive WhatsApp messages')
                        : __('Parent has not agreed to WhatsApp messages yet'),
                    $checkDuplicates && isset($seen[$key]) => __('Duplicate of another message in this queue'),
                    $checkDuplicates && isset($earlier[$key]) => __('Already prepared on :date in “:queue”', $earlier[$key]),
                    default => null,
                };
                $seen[$key] = true;
                $body = $footer !== '' ? $r['body']."\n\n".$footer : $r['body'];

                $message = Message::query()->create([
                    'batch_id' => $batch->id,
                    'type' => $type,
                    'status' => $error ? 'skipped' : 'queued',
                    'error' => $error,
                    'family_id' => $r['family_id'] ?? null,
                    'student_id' => $r['student_id'] ?? null,
                    'recipient_name' => $r['name'] ?? null,
                    'phone' => $phone,
                    'body' => $body,
                    'related_type' => $r['related_type'] ?? null,
                    'related_id' => $r['related_id'] ?? null,
                    'prepared_by' => auth()->id(),
                ]);
                // An automatic provider channel (none is built in yet) reports its own result.
                if (! $error && ! $channel->isInteractive() && $channel->send($message)) {
                    $message->update(['status' => 'sent', 'channel' => $channel->name(), 'sent_at' => now(), 'sent_by' => auth()->id()]);
                }
            }

            return $batch;
        });
    }

    /**
     * Keep the messages of one campus: about a child studying there, or (no child named) to a
     * family with a child there. Rows with neither (rare) are kept.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  int|list<int>  $campusId  one campus or several
     * @return list<array<string, mixed>>
     */
    public static function inCampus(array $rows, int|array $campusId): array
    {
        $campusIds = (array) $campusId;
        $studentIds = array_values(array_unique(array_filter(array_map(fn ($r) => (int) ($r['student_id'] ?? 0), $rows))));
        $familyIds = array_values(array_unique(array_filter(array_map(fn ($r) => empty($r['student_id']) ? (int) ($r['family_id'] ?? 0) : 0, $rows))));
        $students = $studentIds === [] ? [] : Student::query()->whereIn('id', $studentIds)->whereIn('campus_id', $campusIds)->pluck('id')->flip()->all();
        $families = $familyIds === [] ? [] : Student::query()->whereIn('family_id', $familyIds)->where('status', 'active')->whereIn('campus_id', $campusIds)
            ->distinct()->pluck('family_id')->flip()->all();

        return array_values(array_filter($rows, fn ($r) => match (true) {
            ! empty($r['student_id']) => isset($students[(int) $r['student_id']]),
            ! empty($r['family_id']) => isset($families[(int) $r['family_id']]),
            default => true,
        }));
    }

    /**
     * May the signed-in user open this queue? A queue prepared for one campus belongs to it; one
     * prepared for "All campuses" (no campus) is school-wide, for staff who see every campus only.
     */
    public static function canOpenBatch(MessageBatch $batch): bool
    {
        $filters = (array) $batch->filters;
        if (isset($filters['campus_id'])) {
            return CampusContext::allows((int) $filters['campus_id']);
        }
        if (isset($filters['campus_ids']) && is_array($filters['campus_ids'])) {
            $ids = array_map('intval', $filters['campus_ids']);

            return ! CampusContext::restricts() || ($ids !== [] && collect($ids)->every(fn (int $id) => CampusContext::allows($id)));
        }

        return ! CampusContext::restricts();
    }

    /**
     * Limit prepared messages to the campus(es) the signed-in user sees: about a child studying
     * there, or (no child named) to a family with a child there. Staff waiting for a campus see
     * none; messages tied to no family are shown only to staff who may see every campus.
     *
     * @param  Builder<Message>  $query
     * @return Builder<Message>
     */
    public static function visibleMessages(Builder $query): Builder
    {
        $campuses = CampusContext::visibleIds();
        if ($campuses === null) {
            return $query;
        }
        if ($campuses === []) {
            return $query->whereRaw('1 = 0');
        }
        $restricted = CampusContext::restricts();

        return $query->where(fn (Builder $w) => $w
            ->whereIn('messages.student_id', Student::query()->whereIn('campus_id', $campuses)->select('id'))
            ->orWhere(fn (Builder $x) => $x->whereNull('messages.student_id')->where(fn (Builder $y) => $y
                ->whereIn('messages.family_id', Student::query()->whereIn('campus_id', $campuses)->select('family_id'))
                ->when(! $restricted, fn (Builder $z) => $z->orWhereNull('messages.family_id')))));
    }

    /**
     * Same parent (phone), same subject (related record), same child. Messages without a related
     * record (custom text) compare their text instead.
     *
     * @param  array<string, mixed>  $r
     */
    public static function duplicateKey(array $r): string
    {
        $subject = isset($r['related_type']) ? $r['related_type'].':'.$r['related_id'] : 'text:'.md5((string) ($r['body'] ?? ''));

        return pk_phone($r['phone'] ?? null).'|'.$subject.'|'.($r['student_id'] ?? '');
    }

    /**
     * Earlier messages (other queues) that the new rows would repeat, keyed by duplicateKey().
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array{date: string, queue: string}>
     */
    protected function earlierMessages(string $type, array $rows): array
    {
        $window = array_key_exists($type, self::DUPLICATE_WINDOW) ? self::DUPLICATE_WINDOW[$type] : 'ever';
        $relatedIds = array_values(array_unique(array_filter(array_column($rows, 'related_id'))));
        if ($window === null || $relatedIds === []) {
            return [];
        }

        $found = [];
        Message::query()->with('batch:id,title')->where('type', $type)->whereIn('related_id', $relatedIds)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->when($window === 'today', fn ($q) => $q->where('created_at', '>=', now()->startOfDay()))
            ->get(['id', 'batch_id', 'phone', 'related_type', 'related_id', 'student_id', 'created_at'])
            ->each(function (Message $m) use (&$found) {
                $key = static::duplicateKey(['phone' => $m->phone, 'related_type' => $m->related_type, 'related_id' => $m->related_id, 'student_id' => $m->student_id]);
                $found[$key] ??= ['date' => fmt_date($m->created_at, 'd-m-Y H:i'), 'queue' => (string) $m->batch?->title];
            });

        return $found;
    }

    /**
     * A person tapped WhatsApp / SMS / Copy: the text was handed to that app. Whether it was actually
     * sent cannot be seen from here, so it is recorded as "opened" until someone confirms.
     */
    public static function opened(Message $message, string $channel): void
    {
        $message->update(['status' => 'opened', 'channel' => $channel, 'opened_at' => now(), 'sent_by' => auth()->id()]);
    }

    /**
     * Staff confirm they pressed Send in WhatsApp. This is the school's own record, not a delivery report.
     */
    public static function confirmSent(Message $message): void
    {
        $message->update(['status' => 'sent', 'sent_at' => now(), 'sent_by' => auth()->id(), 'opened_at' => $message->opened_at ?? now()]);
    }

    /**
     * Staff say the message did not go: back into the queue.
     */
    public static function reopen(Message $message): void
    {
        $message->update(['status' => 'queued', 'opened_at' => null, 'sent_at' => null, 'sent_by' => null, 'channel' => null]);
    }

    /**
     * @param  array<string, mixed>  $f
     * @return list<array<string, mixed>>
     */
    protected function attendance(string $type, array $f, string $locale): array
    {
        $date = Carbon::parse($f['date'] ?? now());
        $user = auth()->user();
        $sectionIds = $user && ! $user->can('attendance.manage') ? $user->teachingSectionIds() : null;

        return StudentAttendance::query()->where('date', $date->toDateString())->where('status', $type === 'late' ? 'L' : 'A')
            ->when(! empty($f['section_id']), fn ($q) => $q->where('section_id', $f['section_id']))
            ->when($sectionIds !== null, fn ($q) => $q->whereIn('section_id', $sectionIds))
            ->with(['student:id,name,family_id,class_id,section_id', 'student.family', 'student.schoolClass:id,name', 'student.section:id,name'])
            ->get()
            ->map(fn ($a) => [
                'family_id' => $a->student?->family_id,
                'student_id' => $a->student_id,
                'name' => $a->student?->family?->father_name,
                'phone' => $a->student?->family?->contactPhone(),
                'related_type' => 'attendance', 'related_id' => $a->id,
                'body' => Templates::render($type, $locale, [
                    'father_name' => $a->student?->family?->father_name, 'student_name' => $a->student?->name,
                    'class' => $a->student?->classSection(), 'date' => fmt_date($date),
                ]),
            ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $f
     * @return list<array<string, mixed>>
     */
    protected function feeReminders(array $f, string $locale): array
    {
        // Only the defaulters of the campus(es) the user works in (none for staff without a campus).
        $campuses = CampusContext::visibleIds();
        $filters = ['class_id' => $f['class_id'] ?? null, 'min_months' => $f['min_months'] ?? null, 'min_amount' => $f['min_amount'] ?? null];
        $families = collect($campuses ?? [null])
            ->flatMap(fn (?int $campus) => app(DefaulterService::class)->query($filters + ($campus === null ? [] : ['campus_id' => $campus]))
                ->with('activeStudents:id,family_id,name')->get())
            ->unique('id')->values();
        $vouchers = Voucher::query()->whereIn('family_id', $families->pluck('id'))->whereIn('status', Voucher::OPEN)->orderByDesc('month')->get()->unique('family_id')->keyBy('family_id');

        return $families->map(fn (Family $fam) => [
            'family_id' => $fam->id,
            'name' => $fam->father_name,
            'phone' => $fam->contactPhone(),
            'related_type' => 'family', 'related_id' => $fam->id,
            'body' => Templates::render('fee_reminder', $locale, [
                'father_name' => $fam->father_name, 'student_name' => $fam->activeStudents->pluck('name')->join(', '),
                'amount' => money((int) $fam->getAttribute('overdue')), 'link' => isset($vouchers[$fam->id]) ? $vouchers[$fam->id]->shareUrl() : '',
            ]),
        ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $f
     * @return list<array<string, mixed>>
     */
    protected function vouchers(array $f, string $locale): array
    {
        $month = Carbon::parse(($f['month'] ?? now()->format('Y-m')).'-01');

        return Voucher::query()->where('month', $month->toDateString())->whereIn('status', Voucher::OPEN)
            ->when(! empty($f['class_id']), fn ($q) => $q->whereHas('family.students', fn ($s) => $s->where('class_id', $f['class_id'])->where('status', 'active')))
            ->with(['family', 'family.activeStudents:id,family_id,name'])->get()
            ->map(fn (Voucher $v) => [
                'family_id' => $v->family_id,
                'name' => $v->family?->father_name,
                'phone' => $v->family?->contactPhone(),
                'related_type' => 'voucher', 'related_id' => $v->id,
                'body' => Templates::render('voucher', $locale, [
                    'father_name' => $v->family?->father_name, 'student_name' => $v->family?->activeStudents->pluck('name')->join(', '),
                    'month' => $v->monthLabel(), 'amount' => money($v->total), 'due_date' => fmt_date($v->due_date), 'link' => $v->shareUrl(),
                ]),
            ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $f
     * @return list<array<string, mixed>>
     */
    protected function notice(array $f, string $locale): array
    {
        $notice = Notice::query()->findOrFail($f['notice_id'] ?? 0);
        $text = $notice->title.': '.$notice->body;
        // Opens the notice with its pictures, no login needed.
        $link = $notice->shareUrl();

        return $notice->families()->map(fn (Family $fam) => [
            'family_id' => $fam->id, 'name' => $fam->father_name, 'phone' => $fam->contactPhone(),
            'related_type' => 'notice', 'related_id' => $notice->id,
            'body' => Templates::render('notice', $locale, ['title' => $text, 'father_name' => $fam->father_name, 'link' => $link]),
        ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $f
     * @return list<array<string, mixed>>
     */
    protected function custom(array $f, string $locale): array
    {
        $text = trim((string) ($f['text'] ?? ''));
        if ($text === '') {
            throw new InvalidArgumentException(__('Write the message first.'));
        }
        $families = Family::query()
            ->when(! empty($f['family_id']), fn ($q) => $q->whereKey($f['family_id']))
            ->whereHas('students', fn ($s) => $s->where('status', 'active')
                ->when(! empty($f['class_id']), fn ($w) => $w->where('class_id', $f['class_id']))
                ->when(! empty($f['section_id']), fn ($w) => $w->where('section_id', $f['section_id'])))
            ->with('activeStudents:id,family_id,name')->get();

        return $families->map(fn (Family $fam) => [
            'family_id' => $fam->id, 'name' => $fam->father_name, 'phone' => $fam->contactPhone(),
            'body' => strtr($text, ['{father_name}' => $fam->father_name, '{student_name}' => $fam->activeStudents->pluck('name')->join(', '), '{school_name}' => (string) setting('school.name')]),
        ])->values()->all();
    }

    /**
     * Welcome message for newly admitted students: one student ('student_id'), or everyone admitted
     * on or after 'date' (optionally in one class).
     *
     * @param  array<string, mixed>  $f
     * @return list<array<string, mixed>>
     */
    protected function admissions(array $f, string $locale): array
    {
        return Student::query()->where('status', 'active')
            ->when(! empty($f['student_id']),
                fn ($q) => $q->whereKey($f['student_id']),
                fn ($q) => $q->where('admission_date', '>=', Carbon::parse($f['date'] ?? now())->toDateString()))
            ->when(! empty($f['class_id']), fn ($q) => $q->where('class_id', $f['class_id']))
            ->with(['family', 'schoolClass:id,name', 'section:id,name'])->orderBy('admission_date')->orderBy('id')->get()
            ->map(fn (Student $st) => [
                'family_id' => $st->family_id,
                'student_id' => $st->id,
                'name' => $st->family?->father_name,
                'phone' => $st->family?->contactPhone(),
                'related_type' => 'admission', 'related_id' => $st->id,
                'body' => Templates::render('admission', $locale, [
                    'father_name' => $st->family?->father_name, 'student_name' => $st->name, 'class' => $st->classSection(),
                    'date' => fmt_date($st->admission_date), 'admission_no' => $st->admission_no,
                ]),
            ])->values()->all();
    }

    /**
     * Students of a family for message text, e.g. "Ali, Sara".
     */
    public static function childrenNames(Family $family): string
    {
        return Student::query()->where('family_id', $family->id)->where('status', 'active')->pluck('name')->join(', ');
    }
}
