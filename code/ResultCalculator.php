<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\ExamSubject;
use App\Models\GradingScale;
use App\Models\Mark;
use App\Models\Result;
use App\Models\Student;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns marks into results: totals, percentage, grade, pass/fail per subject, and class/section
 * positions. Equal scores share a position (1, 1, 3 by default; or 1, 1, 2 if "dense" is chosen).
 */
class ResultCalculator
{
    public function __construct(protected AttendanceService $attendance) {}

    /**
     * Rank scores. Higher is better. Returns id => position.
     *
     * @param  array<int, float>  $scores  id => score
     * @return array<int, int>
     */
    public static function rank(array $scores, string $method = 'standard'): array
    {
        arsort($scores, SORT_NUMERIC);
        $positions = [];
        $prev = null;
        $position = 0;
        $seen = 0;
        $dense = 0;
        foreach ($scores as $id => $score) {
            $seen++;
            $score = round((float) $score, 4);
            if ($prev === null || $score < $prev) {
                $dense++;
                $position = $method === 'dense' ? $dense : $seen;
                $prev = $score;
            }
            $positions[$id] = $position;
        }

        return $positions;
    }

    /**
     * Compute results for every class in the exam. Teacher/principal remarks are kept.
     */
    public function compute(Exam $exam): int
    {
        if ($exam->isComposite()) {
            $this->fillComposite($exam);
        }
        $scale = $exam->scale ?? GradingScale::default();
        $scale?->loadMissing('bands');
        $examSubjects = ExamSubject::query()->where('exam_id', $exam->id)->with('subject:id,kind')->get()->groupBy('class_id');
        $marks = Mark::query()->where('exam_id', $exam->id)->get()->groupBy('student_id');
        $session = $exam->session;
        $from = Carbon::parse($session->starts_on ?? now()->startOfYear());
        $to = Carbon::parse($exam->end_date ?? now())->min(now());
        $count = 0;

        DB::transaction(function () use ($exam, $scale, $examSubjects, $marks, $from, $to, &$count) {
            foreach ($examSubjects as $classId => $subjects) {
                $students = Student::query()->where('class_id', $classId)
                    ->where(fn ($q) => $q->where('status', 'active')->orWhereIn('id', $marks->keys()))->get(['id', 'section_id', 'religion', 'class_id']);
                $attendance = $this->attendance->percentages($students->pluck('id')->all(), $from, $to);
                $rows = [];

                foreach ($students as $student) {
                    $studentMarks = $marks->get($student->id, collect())->keyBy('subject_id');
                    $obtained = 0.0;
                    $max = 0.0;
                    $failed = 0;
                    $appeared = false;
                    foreach ($subjects as $es) {
                        if (! $es->subject->appliesToReligion($student->religion)) {
                            continue;
                        }
                        $m = $studentMarks->get($es->subject_id);
                        $max += $es->max_marks;
                        $got = ($m && ! $m->is_absent) ? (float) $m->obtained : 0.0;
                        $appeared = $appeared || ($m && ! $m->is_absent && $m->obtained !== null);
                        $obtained += $got;
                        if (! $m || $m->is_absent || $m->obtained === null || $got + 0.0001 < $es->pass_marks) {
                            $failed++;
                        }
                    }
                    if (! $appeared) {
                        continue;
                    }
                    $pct = $max > 0 ? round($obtained * 100 / $max, 2) : 0.0;
                    $grade = $scale ? $scale->gradeFor($pct) : ['grade' => null, 'remark' => null, 'is_pass' => true];
                    $passed = $failed === 0 && $pct + 0.0001 >= $exam->pass_percent;
                    $rows[$student->id] = [
                        'section_id' => $student->section_id, 'total_obtained' => $obtained, 'total_max' => $max, 'percentage' => $pct,
                        'grade' => $grade['grade'], 'remark' => $grade['remark'], 'passed' => $passed, 'failed_subjects' => $failed,
                        'attendance_percent' => $attendance[$student->id] ?? null,
                    ];
                }

                $method = (string) setting('exams.ranking', 'standard');
                $eligible = array_filter($rows, fn ($r) => ! setting('exams.position_only_passed', true) || $r['passed']);
                $classPos = static::rank(array_map(fn ($r) => $r['percentage'], $eligible), $method);
                $sectionPos = [];
                foreach (collect($eligible)->groupBy('section_id', true) as $group) {
                    $sectionPos += static::rank($group->map(fn ($r) => $r['percentage'])->all(), $method);
                }

                Result::query()->where('exam_id', $exam->id)->where('class_id', $classId)->whereNotIn('student_id', array_keys($rows))->delete();
                foreach ($rows as $sid => $r) {
                    $existing = Result::query()->where('exam_id', $exam->id)->where('student_id', $sid)->first();
                    Result::query()->updateOrCreate(['exam_id' => $exam->id, 'student_id' => $sid], [
                        'class_id' => $classId, 'section_id' => $r['section_id'], 'total_obtained' => $r['total_obtained'], 'total_max' => $r['total_max'],
                        'percentage' => $r['percentage'], 'grade' => $r['grade'], 'passed' => $r['passed'], 'failed_subjects' => $r['failed_subjects'],
                        'class_position' => $classPos[$sid] ?? null, 'section_position' => $sectionPos[$sid] ?? null, 'attendance_percent' => $r['attendance_percent'],
                        'principal_remarks' => $existing?->principal_remarks ?: $r['remark'],
                    ]);
                    $count++;
                }
            }
            $exam->update(['computed_at' => now()]);
        });

        return $count;
    }

    /**
     * Combined (weighted) result: each subject's percentage is the weighted average of the component exams.
     */
    public function fillComposite(Exam $exam): void
    {
        $components = collect($exam->components ?? [])->filter(fn ($c) => (float) ($c['weight'] ?? 0) > 0);
        if ($components->isEmpty()) {
            return;
        }
        $compSubjects = ExamSubject::query()->whereIn('exam_id', $components->pluck('exam_id'))->get()->groupBy(fn ($es) => $es->exam_id.'|'.$es->class_id.'|'.$es->subject_id);
        $compMarks = Mark::query()->whereIn('exam_id', $components->pluck('exam_id'))->get()->groupBy(fn ($m) => $m->student_id.'|'.$m->subject_id);
        $weights = $components->mapWithKeys(fn ($c) => [(int) $c['exam_id'] => (float) $c['weight']]);

        foreach (ExamSubject::query()->where('exam_id', $exam->id)->get() as $es) {
            $students = Student::query()->where('class_id', $es->class_id)->where('status', 'active')->pluck('id');
            foreach ($students as $sid) {
                $sum = 0.0;
                $wsum = 0.0;
                $absentAll = true;
                foreach ($weights as $compId => $w) {
                    $cs = $compSubjects->get($compId.'|'.$es->class_id.'|'.$es->subject_id)?->first();
                    $m = $compMarks->get($sid.'|'.$es->subject_id)?->firstWhere('exam_id', $compId);
                    if (! $cs || ! $m) {
                        continue;
                    }
                    $wsum += $w;
                    if (! $m->is_absent && $m->obtained !== null) {
                        $absentAll = false;
                        $sum += $w * ((float) $m->obtained / max(0.01, $cs->max_marks));
                    }
                }
                if ($wsum <= 0) {
                    continue;
                }
                Mark::query()->updateOrCreate(['exam_id' => $exam->id, 'student_id' => $sid, 'subject_id' => $es->subject_id], [
                    'obtained' => $absentAll ? null : round($sum / $wsum * $es->max_marks, 2),
                    'is_absent' => $absentAll,
                ]);
            }
        }
    }

    /**
     * Subject-wise marks for a result card.
     *
     * @return Collection<int, array{subject: string, max: float, pass: float, obtained: float|null, absent: bool, passed: bool, grade: string|null}>
     */
    public function subjectRows(Result $result): Collection
    {
        $exam = $result->exam;
        $scale = $exam->scale ?? GradingScale::default();
        $scale?->loadMissing('bands');
        $student = $result->student;
        $marks = Mark::query()->where('exam_id', $exam->id)->where('student_id', $student->id)->get()->keyBy('subject_id');

        return ExamSubject::query()->where('exam_id', $exam->id)->where('class_id', $result->class_id)->with('subject')->orderBy('id')->get()
            ->filter(fn ($es) => $es->subject->appliesToReligion($student->religion))
            ->map(function ($es) use ($marks, $scale) {
                $m = $marks->get($es->subject_id);
                $obt = $m && ! $m->is_absent ? $m->obtained : null;

                return [
                    'subject' => $es->subject->displayName(),
                    'max' => $es->max_marks,
                    'pass' => $es->pass_marks,
                    'obtained' => $obt,
                    'absent' => (bool) $m?->is_absent,
                    'passed' => $obt !== null && $obt + 0.0001 >= $es->pass_marks,
                    'grade' => $obt !== null && $scale ? $scale->gradeFor($es->max_marks > 0 ? $obt * 100 / $es->max_marks : 0)['grade'] : null,
                ];
            })->values();
    }
}
