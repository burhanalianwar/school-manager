<?php

namespace App\Livewire\Exams;

use App\Models\Exam;
use App\Models\ExamSubject;
use App\Models\Mark;
use App\Models\Section;
use App\Models\SectionSubjectTeacher;
use App\Models\Student;
use App\Models\Subject;
use App\Support\CampusSections;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Title('Marks entry')]
class MarksEntry extends Component
{
    #[Url(as: 'exam', except: '')]
    public string $examId = '';

    #[Url(as: 'section', except: '')]
    public string $sectionId = '';

    #[Url(as: 'subject', except: '')]
    public string $subjectId = '';

    /** @var array<int|string, array{obtained: string, absent: bool}> */
    public array $marks = [];

    public function mount(): void
    {
        abort_unless(auth()->user()->can('exams.marks') || auth()->user()->can('exams.manage'), 403);
        if ($this->examId === '') {
            $this->examId = (string) ($this->exams()->firstWhere('status', 'marks_entry')->id ?? $this->exams()->first()->id ?? '');
        }
        $this->pickDefaults();
        $this->load();
    }

    /**
     * @return Collection<int, Exam>
     */
    protected function exams(): Collection
    {
        return Exam::query()->where('session_id', current_session()?->id)->whereNull('components')->latest('start_date')->latest('id')->get();
    }

    /**
     * Section/subject pairs this user may enter: everything for exam managers, else own subjects + class-teacher sections.
     *
     * @return Collection<int, array{section_id: int, subject_id: int}>
     */
    protected function allowedPairs(): Collection
    {
        $user = auth()->user();
        $exam = Exam::query()->find($this->examId);
        if (! $exam) {
            return collect();
        }
        $examSubjects = ExamSubject::query()->where('exam_id', $exam->id)->get(['class_id', 'subject_id']);
        // Only the current campus's sections (a member of staff locked to a campus never sees another's).
        $sections = CampusSections::query()->whereIn('class_id', $exam->class_ids ?? [])->get(['id', 'class_id', 'class_teacher_id']);
        $manage = $user->can('exams.manage');
        $taught = SectionSubjectTeacher::query()->where('teacher_id', $user->id)->get(['section_id', 'subject_id'])->map(fn ($r) => $r->section_id.'|'.$r->subject_id)->flip();

        $pairs = collect();
        foreach ($sections as $s) {
            foreach ($examSubjects->where('class_id', $s->class_id) as $es) {
                if ($manage || $s->class_teacher_id === $user->id || isset($taught[$s->id.'|'.$es->subject_id])) {
                    $pairs->push(['section_id' => $s->id, 'subject_id' => $es->subject_id]);
                }
            }
        }

        return $pairs;
    }

    protected function pickDefaults(): void
    {
        $pairs = $this->allowedPairs();
        if ($this->sectionId === '' || ! $pairs->contains('section_id', (int) $this->sectionId)) {
            $this->sectionId = (string) ($pairs->first()['section_id'] ?? '');
        }
        $forSection = $pairs->where('section_id', (int) $this->sectionId);
        if ($this->subjectId === '' || ! $forSection->contains('subject_id', (int) $this->subjectId)) {
            $this->subjectId = (string) ($forSection->first()['subject_id'] ?? '');
        }
    }

    public function updatedExamId(): void
    {
        $this->pickDefaults();
        $this->load();
    }

    public function updatedSectionId(): void
    {
        $this->pickDefaults();
        $this->load();
    }

    public function updatedSubjectId(): void
    {
        $this->load();
    }

    protected function load(): void
    {
        $this->marks = [];
        foreach ($this->students() as $s) {
            $this->marks[$s->id] = ['obtained' => '', 'absent' => false];
        }
        if ($this->examId && $this->subjectId) {
            foreach (Mark::query()->where('exam_id', $this->examId)->where('subject_id', $this->subjectId)->whereIn('student_id', array_keys($this->marks))->get() as $m) {
                $this->marks[$m->student_id] = ['obtained' => $m->obtained === null ? '' : (string) ($m->obtained + 0), 'absent' => $m->is_absent];
            }
        }
    }

    /**
     * @return Collection<int, Student>
     */
    protected function students(): Collection
    {
        if ($this->sectionId === '' || $this->subjectId === '') {
            return collect();
        }
        $subject = Subject::query()->find($this->subjectId);

        return Student::query()->active()->where('section_id', $this->sectionId)->orderByRaw('CAST(roll_no AS UNSIGNED)')->orderBy('name')
            ->get(['id', 'name', 'roll_no', 'religion'])
            ->filter(fn ($s) => ! $subject || $subject->appliesToReligion($s->religion))->values();
    }

    protected function examSubject(): ?ExamSubject
    {
        $section = Section::query()->find($this->sectionId);

        return $section ? ExamSubject::query()->where('exam_id', $this->examId)->where('class_id', $section->class_id)->where('subject_id', $this->subjectId)->first() : null;
    }

    protected function canEdit(): bool
    {
        $exam = Exam::query()->find($this->examId);
        if (! $exam || ! $this->allowedPairs()->contains(fn ($p) => $p['section_id'] === (int) $this->sectionId && $p['subject_id'] === (int) $this->subjectId)) {
            return false;
        }

        return $exam->marksOpen();
    }

    /**
     * Autosave each cell as it changes.
     */
    public function updatedMarks(mixed $value, string $key): void
    {
        [$studentId, $field] = array_pad(explode('.', $key), 2, null);
        $studentId = (int) $studentId;
        // The key comes from the browser: the student must really be in this section (and campus).
        abort_unless($this->canEdit() && isset($this->marks[$studentId]) && $this->students()->contains('id', $studentId), 403);
        $es = $this->examSubject();
        abort_unless($es !== null, 404);

        $row = $this->marks[$studentId];
        $obtained = trim((string) $row['obtained']);
        $this->resetErrorBag("marks.$studentId.obtained");
        if ($field === 'absent' && $row['absent']) {
            $obtained = '';
            $this->marks[$studentId]['obtained'] = '';
        }
        if ($obtained !== '' && (! is_numeric($obtained) || (float) $obtained < 0 || (float) $obtained > $es->max_marks)) {
            $this->addError("marks.$studentId.obtained", __('0 to :max', ['max' => $es->max_marks + 0]));

            return;
        }
        if ($obtained !== '' && fmod((float) $obtained * 2, 1.0) !== 0.0) {
            $this->addError("marks.$studentId.obtained", __('Use whole or half marks'));

            return;
        }
        if ($obtained !== '') {
            $this->marks[$studentId]['absent'] = false;
        }

        Mark::query()->updateOrCreate(
            ['exam_id' => (int) $this->examId, 'student_id' => $studentId, 'subject_id' => (int) $this->subjectId],
            ['obtained' => $obtained === '' ? null : (float) $obtained, 'is_absent' => (bool) $this->marks[$studentId]['absent'], 'entered_by' => auth()->id()],
        );
        $this->dispatch('mark-saved', id: $studentId);
    }

    public function render(): View
    {
        $pairs = $this->allowedPairs();
        $sectionNames = Section::query()->whereIn('sections.id', $pairs->pluck('section_id')->unique())->ordered()->with('schoolClass:id,name')->get()
            ->mapWithKeys(fn ($s) => [$s->id => CampusSections::name($s)]);
        $subjectNames = Subject::query()->whereIn('id', $pairs->where('section_id', (int) $this->sectionId)->pluck('subject_id'))->pluck('name', 'id');
        $es = $this->examSubject();
        $filled = collect($this->marks)->filter(fn ($m) => $m['obtained'] !== '' || $m['absent'])->count();

        return view('livewire.exams.marks-entry', [
            'exams' => $this->exams()->pluck('name', 'id'),
            'exam' => Exam::query()->find($this->examId),
            'sectionNames' => $sectionNames,
            'subjectNames' => $subjectNames,
            'students' => $this->students(),
            'es' => $es,
            'canEdit' => $this->canEdit(),
            'filled' => $filled,
        ]);
    }
}
