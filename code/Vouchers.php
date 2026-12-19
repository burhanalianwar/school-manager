<?php

namespace App\Livewire\Fees;

use App\Livewire\Concerns\WithTable;
use App\Models\Campus;
use App\Models\Family;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Voucher;
use App\Services\FamilyService;
use App\Services\Fees\CampusScope;
use App\Services\Fees\VoucherGenerator;
use App\Support\CampusContext;
use App\Support\Exporter;
use App\Tasks\TaskRunner;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Title('Vouchers')]
class Vouchers extends Component
{
    use WithTable;

    #[Url(except: '')]
    public string $month = '';

    #[Url(except: '')]
    public string $classId = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'task', except: '')]
    public string $taskFilter = '';

    // Generate form
    public bool $showGenerate = false;

    /** @var array<string, mixed> */
    public array $gen = [];

    public ?int $taskId = null;

    public ?int $pdfTaskId = null;

    public int $copies = 3;

    public function mount(): void
    {
        $this->authorize('fees.view');
        $this->copies = (int) setting('fees.voucher_copies', 3);
    }

    public function openGenerate(): void
    {
        $this->authorize('fees.vouchers');
        $m = now()->startOfMonth();
        $this->gen = [
            'month' => $m->format('Y-m'),
            'issue_date' => now()->toDateString(),
            'due_date' => $m->copy()->day(min(28, (int) setting('fees.due_day', 10)))->toDateString(),
            'scope' => 'school', 'class_id' => '', 'section_id' => '', 'family_search' => '', 'family_id' => '',
            'mode' => (string) setting('fees.voucher_mode', 'family'),
            'months_count' => '1', 'regenerate' => false,
        ];
        $this->resetValidation();
        $this->showGenerate = true;
    }

    public function updatedGenMonth(): void
    {
        if (preg_match('/^\d{4}-\d{2}$/', (string) $this->gen['month'])) {
            $first = Carbon::parse($this->gen['month'].'-01');
            $this->gen['issue_date'] = $first->lt(now()) ? $first->toDateString() : now()->toDateString();
            $this->gen['due_date'] = $first->copy()->day(min(28, (int) setting('fees.due_day', 10)))->toDateString();
        }
    }

    public function generate(TaskRunner $runner): void
    {
        $this->authorize('fees.vouchers');
        $this->validate([
            'gen.month' => ['required', 'date_format:Y-m'],
            'gen.issue_date' => ['required', 'date'],
            'gen.due_date' => ['required', 'date', 'after_or_equal:gen.issue_date'],
            'gen.scope' => ['required', 'in:school,class,section,family'],
            'gen.class_id' => ['required_if:gen.scope,class', 'nullable', 'exists:school_classes,id'],
            'gen.section_id' => ['required_if:gen.scope,section', 'nullable', 'exists:sections,id'],
            'gen.family_id' => ['required_if:gen.scope,family', 'nullable', 'exists:families,id'],
            'gen.mode' => ['required', 'in:family,student'],
            'gen.months_count' => ['required', 'integer', 'between:1,6'],
        ], ['gen.family_id.required_if' => __('Choose the family.')]);
        $campusId = CampusContext::id();
        // Staff limited to a campus bill only their campus: never the whole school (no campus yet,
        // a deactivated campus, or classes in several campuses).
        abort_if(CampusContext::restricts() && ($campusId === null || $campusId === CampusContext::NONE), 403, __('You have not been given a campus yet.'));
        if ($campusId !== null && $this->gen['scope'] === 'section' && ! Section::query()->whereKey($this->gen['section_id'])->where('campus_id', $campusId)->exists()) {
            $this->addError('gen.section_id', __('This section is in another campus.'));

            return;
        }
        if ($this->gen['scope'] === 'family' && ! CampusScope::familyInContext((int) $this->gen['family_id'])) {
            $this->addError('gen.family_id', __('This family belongs to another campus.'));

            return;
        }

        $scope = match ($this->gen['scope']) {
            'class' => ['class_id' => (int) $this->gen['class_id']],
            'section' => ['section_id' => (int) $this->gen['section_id']],
            'family' => ['family_id' => (int) $this->gen['family_id']],
            default => [],
        };
        // With a campus chosen in the top bar, only that campus's students are billed.
        if ($campusId !== null) {
            $scope['campus_id'] = $campusId;
        }
        $month = Carbon::parse($this->gen['month'].'-01');
        $label = $campusId !== null ? __('Generating vouchers for :m', ['m' => $month->format('M Y')]).' – '.CampusContext::label() : __('Generating vouchers for :m', ['m' => $month->format('M Y')]);
        $task = $runner->start('vouchers.generate', $label, [
            'month' => $month->toDateString(),
            'issue_date' => $this->gen['issue_date'],
            'due_date' => $this->gen['due_date'],
            'mode' => $this->gen['mode'],
            'months_count' => (int) $this->gen['months_count'],
            'regenerate' => (bool) $this->gen['regenerate'],
            'scope' => $scope,
        ]);
        $this->taskId = $task->id;
        $this->showGenerate = false;
    }

    /**
     * @return Builder<Voucher>
     */
    protected function query(): Builder
    {
        $term = trim($this->search);

        return CampusScope::records(Voucher::query(), CampusContext::id(), 'vouchers')
            ->with(['family:id,code,father_name,father_phone,father_whatsapp', 'student:id,name'])
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', $term)
                ->orWhereHas('family', fn ($f) => $f->where('code', $term)->orWhere('father_name', 'like', $this->like())->orWhere('father_phone', preg_replace('/\D/', '', $term) ?: '-'))
                ->orWhereHas('family.students', fn ($s) => $s->where('name', 'like', $this->like()))))
            ->when($this->month !== '', fn ($q) => $q->where('month', $this->month.'-01'))
            ->when($this->status !== '', fn ($q) => $this->status === 'overdue'
                ? $q->whereIn('status', Voucher::OPEN)->where('due_date', '<', now()->toDateString())
                : $q->where('status', $this->status))
            ->when($this->classId !== '', fn ($q) => $q->whereHas('family.students', fn ($s) => $s->where('class_id', $this->classId)->where('status', 'active')))
            ->when($this->taskFilter !== '', fn ($q) => $q->where('task_id', $this->taskFilter))
            ->orderByDesc('month')->orderBy('number');
    }

    /**
     * @return list<int>
     */
    protected function selectedIds(): array
    {
        return $this->query()->where('status', '!=', 'cancelled')->limit(1500)->pluck('id')->all();
    }

    public function printUrl(): string
    {
        return route('vouchers.print', ['ids' => implode(',', array_slice($this->selectedIds(), 0, 600)), 'copies' => $this->copies]);
    }

    public function makePdf(TaskRunner $runner): void
    {
        $this->authorize('fees.view');
        $ids = $this->selectedIds();
        if ($ids === []) {
            $this->dispatch('toast', message: __('No vouchers to print.'), type: 'error');

            return;
        }
        $this->pdfTaskId = $runner->start('vouchers.pdf', __('Preparing :n vouchers for printing', ['n' => count($ids)]), ['voucher_ids' => $ids, 'copies' => $this->copies])->id;
    }

    public function cancel(int $id, string $reason, VoucherGenerator $generator): void
    {
        $this->authorize('fees.vouchers');
        $voucher = CampusScope::records(Voucher::query(), CampusContext::id(), 'vouchers')->findOrFail($id);
        abort_unless($voucher->isOpen(), 422);
        $generator->cancel($voucher, $reason ?: 'Cancelled');
        $this->dispatch('toast', message: __('Voucher cancelled.'));
    }

    public function export(string $format = 'xlsx'): StreamedResponse
    {
        $this->authorize('fees.view');

        return Exporter::download(CampusScope::fileName('vouchers'), [
            'Voucher No' => 'number',
            'Month' => fn ($v) => $v->month->format('M Y'),
            'Family' => 'family.code',
            'Father' => 'family.father_name',
            'Current' => 'current_amount',
            'Arrears' => 'arrears',
            'Total' => 'total',
            'After due date' => fn ($v) => $v->totalAfterDue(),
            'Due date' => 'due_date',
            'Status' => 'status',
        ], $this->query(), $format);
    }

    public function render(): View
    {
        $familyResults = ($this->showGenerate && ($this->gen['scope'] ?? '') === 'family' && mb_strlen((string) ($this->gen['family_search'] ?? '')) >= 2)
            ? FamilyService::search((string) $this->gen['family_search'], 12)->filter(fn ($f) => CampusScope::familyInContext($f))->take(6)
            : collect();

        $summary = $this->query()->reorder()->selectRaw("COUNT(*) as n, SUM(total) as total, SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) as paid")->first();

        return view('livewire.fees.vouchers', [
            'vouchers' => $this->query()->paginate($this->perPage),
            'classes' => SchoolClass::options(),
            'sections' => CampusContext::scope(Section::query(), 'sections.campus_id')->ordered()->with('schoolClass:id,name')->get()->mapWithKeys(fn ($s) => [$s->id => $s->schoolClass?->name.' '.$s->name]),
            'familyResults' => $familyResults,
            'chosenFamily' => ! empty($this->gen['family_id']) && CampusScope::familyInContext((int) $this->gen['family_id']) ? Family::query()->find($this->gen['family_id']) : null,
            'months' => CampusScope::records(Voucher::query(), CampusContext::id(), 'vouchers')->selectRaw("DISTINCT DATE_FORMAT(month, '%Y-%m') as m")->orderByDesc('m')->limit(24)->pluck('m'),
            'summary' => $summary,
            'multiCampus' => Campus::isMulti(),
            'campusName' => CampusContext::current()?->name,
        ]);
    }
}
