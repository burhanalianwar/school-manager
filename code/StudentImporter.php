<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Family;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Rules\PakMobile;
use DateTimeInterface;
use Generator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * Reads a school's existing Excel/CSV student list, maps columns, validates and imports rows.
 */
class StudentImporter
{
    /** @var array<string, SchoolClass>|null */
    protected ?array $classMap = null;

    /**
     * Target fields => header words that usually mean that field.
     *
     * @return array<string, array{label: string, guess: list<string>, required: bool}>
     */
    public static function fields(): array
    {
        return [
            'name' => ['label' => 'Student name', 'guess' => ['student name', 'name', 'student', 'name of student'], 'required' => true],
            'father_name' => ['label' => 'Father name', 'guess' => ['father name', 'father', "father's name", 'f name', 'fathername', 'guardian'], 'required' => true],
            'class' => ['label' => 'Class', 'guess' => ['class', 'grade', 'class name'], 'required' => true],
            'section' => ['label' => 'Section', 'guess' => ['section', 'sec'], 'required' => false],
            'gender' => ['label' => 'Gender', 'guess' => ['gender', 'sex', 'boy/girl'], 'required' => false],
            'father_phone' => ['label' => 'Mobile', 'guess' => ['mobile', 'phone', 'contact', 'cell', 'father mobile', 'mobile no', 'contact no', 'phone no'], 'required' => true],
            'father_whatsapp' => ['label' => 'WhatsApp', 'guess' => ['whatsapp', 'whatsapp no'], 'required' => false],
            'dob' => ['label' => 'Date of birth', 'guess' => ['dob', 'date of birth', 'birth date', 'd.o.b'], 'required' => false],
            'b_form' => ['label' => 'B-Form', 'guess' => ['b-form', 'bform', 'b form', 'b-form no', 'form b'], 'required' => false],
            'father_cnic' => ['label' => 'Father CNIC', 'guess' => ['cnic', 'father cnic', 'nic', 'id card'], 'required' => false],
            'roll_no' => ['label' => 'Roll no', 'guess' => ['roll', 'roll no', 'roll number', 'roll #'], 'required' => false],
            'admission_no' => ['label' => 'Admission no', 'guess' => ['admission no', 'adm no', 'admission number', 'gr no', 'reg no', 'registration no'], 'required' => false],
            'admission_date' => ['label' => 'Admission date', 'guess' => ['admission date', 'date of admission', 'doa'], 'required' => false],
            'address' => ['label' => 'Address', 'guess' => ['address', 'home address', 'residence'], 'required' => false],
            'religion' => ['label' => 'Religion', 'guess' => ['religion'], 'required' => false],
            'mother_name' => ['label' => 'Mother name', 'guess' => ['mother name', 'mother'], 'required' => false],
            'father_occupation' => ['label' => 'Occupation', 'guess' => ['occupation', 'profession', 'father occupation'], 'required' => false],
        ];
    }

    /**
     * @return Generator<int, list<mixed>>
     */
    public function rows(string $path): Generator
    {
        $full = Storage::disk('local')->path($path);
        $reader = str_ends_with(strtolower($path), '.csv') ? new CsvReader : new XlsxReader;
        $reader->open($full);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    yield $row->toArray();
                }
                break; // first sheet only
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * @return list<string>
     */
    public function header(string $path): array
    {
        foreach ($this->rows($path) as $row) {
            return array_map(fn ($v) => trim((string) ($v instanceof DateTimeInterface ? $v->format('Y-m-d') : $v)), $row);
        }

        return [];
    }

    /**
     * @param  list<string>  $header
     * @return array<string, string> field => column index (as string) or ''
     */
    public function guessMapping(array $header): array
    {
        $norm = array_map(fn ($h) => strtolower(trim(preg_replace('/[^a-z0-9\'\/\-\. ]/i', ' ', $h))), $header);
        $mapping = [];
        $used = [];
        foreach (static::fields() as $field => $def) {
            $mapping[$field] = '';
            foreach ($def['guess'] as $guess) {
                $idx = array_search($guess, $norm, true);
                if ($idx !== false && ! in_array($idx, $used, true)) {
                    $mapping[$field] = (string) $idx;
                    $used[] = $idx;
                    break;
                }
            }
        }

        return $mapping;
    }

    /**
     * Normalise a class label from a spreadsheet ("1", "One", "I", "Class-1", "KG", "PG") to a class.
     */
    public function matchClass(string $label): ?SchoolClass
    {
        if ($this->classMap === null) {
            $this->classMap = [];
            foreach (SchoolClass::query()->get() as $c) {
                $this->classMap[static::classKey($c->name)] = $c;
            }
        }

        return $this->classMap[static::classKey($label)] ?? null;
    }

    public static function classKey(string $label): string
    {
        $s = strtolower(trim($label));
        $s = preg_replace('/\b(class|grade|std|standard|jamaat)\b|[\-_.#]/', ' ', $s);
        $s = trim(preg_replace('/\s+/', ' ', (string) $s));
        $words = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
            'first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'eighth' => 8, 'ninth' => 9, 'tenth' => 10,
            'i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4, 'v' => 5, 'vi' => 6, 'vii' => 7, 'viii' => 8, 'ix' => 9, 'x' => 10,
            '1st' => 1, '2nd' => 2, '3rd' => 3, '4th' => 4, '5th' => 5, '6th' => 6, '7th' => 7, '8th' => 8, '9th' => 9, '10th' => 10];
        if (isset($words[$s])) {
            return (string) $words[$s];
        }
        $aliases = ['pg' => 'playgroup', 'play group' => 'playgroup', 'play' => 'playgroup', 'kg' => 'prep', 'kg 1' => 'nursery', 'kg 2' => 'prep',
            'kindergarten' => 'prep', 'montessori' => 'nursery', 'nur' => 'nursery', 'matric' => '10'];

        return $aliases[$s] ?? str_replace(' ', '', $s);
    }

    public static function parseDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->toDateString();
        }
        $v = trim((string) $value);
        if ($v === '') {
            return null;
        }
        if (is_numeric($v) && (int) $v > 20000 && (int) $v < 60000) { // Excel serial date
            return Carbon::create(1899, 12, 30)->addDays((int) $v)->toDateString();
        }
        foreach (['d-m-Y', 'd/m/Y', 'd.m.Y', 'Y-m-d', 'd-m-y', 'd/m/y', 'd M Y', 'd-M-Y'] as $fmt) {
            try {
                $d = Carbon::createFromFormat($fmt, $v);
                if ($d && $d->format($fmt) === $v || ($d && $d->year > 1950 && $d->year < 2100)) {
                    return $d->toDateString();
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * Turn one spreadsheet row into clean data + a list of problems.
     *
     * @param  list<mixed>  $row
     * @param  array<string, string>  $mapping
     * @param  array<string, string>  $defaults  e.g. ['gender' => 'male']
     * @return array{data: array<string, mixed>, errors: list<string>}
     */
    public function parseRow(array $row, array $mapping, array $defaults = []): array
    {
        $get = function (string $field) use ($row, $mapping) {
            $idx = $mapping[$field] ?? '';
            if ($idx === '' || ! array_key_exists((int) $idx, $row)) {
                return null;
            }
            $v = $row[(int) $idx];

            return $v instanceof DateTimeInterface ? $v : (is_string($v) ? trim($v) : (is_null($v) ? null : (string) $v));
        };

        $errors = [];
        $data = [];
        $data['name'] = (string) $get('name');
        $data['father_name'] = (string) $get('father_name');
        if ($data['name'] === '') {
            $errors[] = __('Student name is missing');
        }
        if ($data['father_name'] === '') {
            $errors[] = __('Father name is missing');
        }

        $classLabel = (string) $get('class');
        $class = $classLabel !== '' ? $this->matchClass($classLabel) : null;
        if (! $class) {
            $errors[] = $classLabel === '' ? __('Class is missing') : __('Unknown class ":c"', ['c' => $classLabel]);
        }
        $data['class_id'] = $class?->id;
        // With several campuses, only sections of the chosen campus.
        $campusId = isset($defaults['campus_id']) && $defaults['campus_id'] !== '' ? (int) $defaults['campus_id'] : null;
        $data['campus_id'] = $campusId;
        $sections = fn () => Section::query()->where('class_id', $class->id ?? 0)->when($campusId !== null, fn ($q) => $q->where('campus_id', $campusId));
        $sectionName = strtoupper((string) ($get('section') ?: 'A'));
        $section = $class ? $sections()->where('name', $sectionName)->first() : null;
        $data['section_id'] = $section->id ?? ($class ? $sections()->orderBy('name')->value('id') : null);

        $g = strtolower((string) $get('gender'));
        $data['gender'] = match (true) {
            in_array($g, ['m', 'male', 'boy', 'b', 'son'], true) => 'male',
            in_array($g, ['f', 'female', 'girl', 'g', 'daughter'], true) => 'female',
            default => $defaults['gender'] ?? null,
        };
        if (! $data['gender']) {
            $errors[] = __('Gender is missing');
        }

        $phoneRaw = (string) $get('father_phone');
        $data['father_phone'] = PakMobile::normalise($phoneRaw);
        if (! $data['father_phone'] || ! preg_match('/^03\d{9}$/', $data['father_phone'])) {
            $errors[] = $phoneRaw === '' ? __('Mobile number is missing') : __('Mobile number ":p" is not valid', ['p' => $phoneRaw]);
        }
        $wa = PakMobile::normalise((string) $get('father_whatsapp'));
        $data['father_whatsapp'] = $wa && preg_match('/^03\d{9}$/', $wa) ? $wa : $data['father_phone'];

        $dobRaw = $get('dob');
        $data['dob'] = static::parseDate($dobRaw);
        if ($dobRaw && ! $data['dob']) {
            $errors[] = __('Date of birth is not a valid date');
        }
        $adm = $get('admission_date');
        $data['admission_date'] = static::parseDate($adm) ?? now()->toDateString();

        foreach (['b_form', 'father_cnic'] as $f) {
            $raw = (string) $get($f);
            $data[$f] = $raw !== '' ? format_cnic($raw) : null;
            if ($data[$f] && ! preg_match('/^\d{5}-\d{7}-\d$/', $data[$f])) {
                $errors[] = __(':field ":v" must have 13 digits', ['field' => $f === 'b_form' ? 'B-Form' : 'CNIC', 'v' => $raw]);
            }
        }
        $data['roll_no'] = $get('roll_no') ?: null;
        $data['admission_no'] = $get('admission_no') ?: null;
        if ($data['admission_no'] && Student::withTrashed()->where('admission_no', $data['admission_no'])->exists()) {
            $errors[] = __('Admission no :n already exists', ['n' => $data['admission_no']]);
        }
        $data['address'] = $get('address') ?: null;
        $rel = strtolower((string) $get('religion'));
        $data['religion'] = match (true) {
            $rel === '' || str_starts_with($rel, 'isl') || str_starts_with($rel, 'mus') => 'Islam',
            str_starts_with($rel, 'chr') => 'Christianity',
            str_starts_with($rel, 'hin') => 'Hinduism',
            str_starts_with($rel, 'sik') => 'Sikhism',
            default => 'Other',
        };
        $data['mother_name'] = $get('mother_name') ?: null;
        $data['father_occupation'] = $get('father_occupation') ?: null;

        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * Create the student (and family if new). Siblings are linked by father's mobile + name.
     *
     * @param  array<string, mixed>  $d
     */
    public function import(array $d): Student
    {
        return DB::transaction(function () use ($d) {
            $family = Family::query()
                ->where('father_phone', $d['father_phone'])
                ->where(fn ($q) => $q->where('father_name', $d['father_name'])->when($d['father_cnic'], fn ($c) => $c->orWhere('father_cnic', $d['father_cnic'])))
                ->first();
            $section = $d['section_id'] ? Section::query()->find($d['section_id']) : null;

            if (! $family) {
                $family = Family::query()->create([
                    'campus_id' => $section->campus_id ?? $d['campus_id'] ?? null,
                    'father_name' => $d['father_name'],
                    'father_phone' => $d['father_phone'],
                    'father_whatsapp' => $d['father_whatsapp'],
                    'father_cnic' => $d['father_cnic'],
                    'father_occupation' => $d['father_occupation'],
                    'mother_name' => $d['mother_name'],
                    'address' => $d['address'],
                ]);
            }

            $student = Student::query()->create([
                'campus_id' => $section->campus_id ?? $d['campus_id'] ?? $family->campus_id,
                'family_id' => $family->id,
                'admission_no' => $d['admission_no'],
                'roll_no' => $d['roll_no'],
                'name' => $d['name'],
                'father_name' => $family->father_name,
                'gender' => $d['gender'],
                'dob' => $d['dob'],
                'b_form' => $d['b_form'],
                'religion' => $d['religion'],
                'address' => $d['address'] ?? $family->address,
                'admission_date' => $d['admission_date'],
                'admission_class_id' => $d['class_id'],
                'class_id' => $d['class_id'],
                'section_id' => $d['section_id'],
                'status' => 'active',
            ]);

            if ($session = AcademicSession::current()) {
                StudentEnrollment::query()->firstOrCreate(
                    ['student_id' => $student->id, 'session_id' => $session->id],
                    ['class_id' => $student->class_id, 'section_id' => $student->section_id, 'roll_no' => $student->roll_no],
                );
            }

            return $student;
        });
    }

    /**
     * Validate every row (preview).
     *
     * @param  array<string, string>  $mapping
     * @param  array<string, string>  $defaults
     * @return array{total: int, valid: int, invalid: int, rows: Collection<int, array{line: int, data: array<string, mixed>, errors: list<string>}>}
     */
    public function preview(string $path, array $mapping, array $defaults, int $show = 50): array
    {
        $rows = collect();
        $total = 0;
        $invalid = 0;
        $seenAdm = [];
        $first = true;
        foreach ($this->rows($path) as $i => $row) {
            if ($first) {
                $first = false;

                continue;
            }
            if (count(array_filter($row, fn ($v) => $v !== null && $v !== '')) === 0) {
                continue;
            }
            $total++;
            $parsed = $this->parseRow($row, $mapping, $defaults);
            if ($parsed['data']['admission_no']) {
                if (isset($seenAdm[$parsed['data']['admission_no']])) {
                    $parsed['errors'][] = __('Admission no :n appears twice in the file', ['n' => $parsed['data']['admission_no']]);
                }
                $seenAdm[$parsed['data']['admission_no']] = true;
            }
            if ($parsed['errors']) {
                $invalid++;
            }
            if ($rows->count() < $show || ($parsed['errors'] && $rows->where('errors', '!=', [])->count() < $show)) {
                $rows->push(['line' => $i + 1, 'data' => $parsed['data'], 'errors' => $parsed['errors']]);
            }
        }

        return ['total' => $total, 'valid' => $total - $invalid, 'invalid' => $invalid, 'rows' => $rows];
    }
}
