<?php

use App\Livewire\Families\Index as FamiliesIndex;
use App\Livewire\Families\Show;
use App\Livewire\Fees\FamilyLedger;
use App\Livewire\Finance\Expenses;
use App\Livewire\Payroll\Index as PayrollIndex;
use App\Livewire\Staff\Form as StaffForm;
use App\Livewire\Users\Index as UsersIndex;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Family;
use App\Models\FeeCharge;
use App\Models\PushDevice;
use App\Models\SalaryAdvance;
use App\Models\Staff;
use App\Models\User;
use App\Push\PushConfig;
use App\Services\PayrollService;
use App\Support\Exporter;
use App\Support\Installer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use Spatie\Permission\Models\Role;

/*
 * Security review (third round): forms keep only their own fields, PINs can't be guessed,
 * spreadsheets never run formulas, a new password signs out other devices, public salary slips
 * hide CNIC/bank numbers, the installer never reopens, users.manage can't hand out more power.
 */

beforeEach(fn () => $this->bootSchool());

it('ignores hidden fields added to the expense form (no reading other private files)', function () {
    $this->actingAs($this->userWithRole('accountant'));
    $cat = ExpenseCategory::query()->create(['name' => 'Utilities']);

    Livewire::test(Expenses::class)->call('create')
        ->set('form.expense_category_id', (string) $cat->id)->set('form.amount', '900')
        ->set('form.attachment', 'exports/school-data.zip')->set('form.created_by', '999')
        ->call('save')->assertHasNoErrors();

    $e = Expense::query()->sole();
    expect($e->attachment)->toBeNull()->and($e->created_by)->toBe(auth()->id());
});

it('ignores a hidden contract file and photo added to the staff form', function () {
    $this->actingAs($this->userWithRole('owner'));
    Livewire::test(StaffForm::class)
        ->set('form.name', 'Ayesha')->set('form.designation', 'Teacher')
        ->set('form.contract_document', 'backups/backup-2026.zip')->set('form.photo', 'staff/someone-else.jpg')
        ->call('save')->assertHasNoErrors();

    $s = Staff::query()->sole();
    expect($s->contract_document)->toBeNull()->and($s->photo)->toBeNull();
});

it('keeps a new salary advance active and recorded by the person saving it', function () {
    $this->actingAs($me = $this->userWithRole('accountant'));
    $staff = Staff::query()->create(['name' => 'Saima', 'designation' => 'Teacher', 'basic_salary' => 30000]);

    Livewire::test(PayrollIndex::class)->call('newAdvance')
        ->set('advance', ['staff_id' => (string) $staff->id, 'amount' => '5000', 'installment' => '1000', 'given_on' => now()->toDateString(), 'reason' => '',
            'status' => 'closed', 'created_by' => '1'])
        ->call('saveAdvance')->assertHasNoErrors();

    $a = SalaryAdvance::query()->sole();
    expect($a->status)->toBe('active')->and($a->created_by)->toBe($me->id);
});

it('locks an account after wrong tries from any device, longer each time', function () {
    $this->userWithRole('parent', ['phone' => '03001234567', 'password' => '123456']);
    foreach (range(1, 5) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])
            ->post('/login', ['login' => '0300-1234567', 'password' => '00000'.$i])->assertSessionHasErrors('login');
    }
    // Even the right PIN from a new address waits until the lock ends.
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])
        ->post('/login', ['login' => '+92 300 1234567', 'password' => '123456'])->assertSessionHasErrors('login');
    $this->assertGuest();

    $this->travel(61)->seconds();
    foreach (range(1, 5) as $i) {
        $this->post('/login', ['login' => '03001234567', 'password' => 'wrong'.$i]);
    }
    $this->travel(2)->minutes();
    $this->post('/login', ['login' => '03001234567', 'password' => '123456'])->assertSessionHasErrors('login');
    $this->travel(4)->minutes();
    $this->post('/login', ['login' => '03001234567', 'password' => '123456'])->assertRedirect();
    $this->assertAuthenticated();
});

it('gives parents 6-digit PINs', function () {
    $this->actingAs($this->userWithRole('principal'));
    $family = Family::factory()->create(['father_phone' => '03111234567']);
    $pin = Livewire::test(Show::class, ['family' => $family])->call('portalAccess')->get('newPin');
    expect($pin)->toMatch('/^\d{6}$/');
});

it('never turns typed text into a spreadsheet formula', function () {
    $xlsx = Exporter::row(['=HYPERLINK("http://evil.example","Click")', 42, '-500', '+92 300 1234567']);
    expect($xlsx->getCells()[0])->toBeInstanceOf(StringCell::class)->not->toBeInstanceOf(FormulaCell::class)
        ->and($xlsx->getCells()[1])->toBeInstanceOf(NumericCell::class);

    $csv = Exporter::row(['=1+2', '@SUM(A1)', '-500', '+92 300 1234567', 'Ali'], true);
    expect(array_map(fn ($c) => $c->getValue(), $csv->getCells()))->toBe(["'=1+2", "'@SUM(A1)", '-500', "'+92 300 1234567", 'Ali']);
});

it('signs out other devices when the password or PIN changes', function () {
    $user = $this->userWithRole('teacher', ['email' => 't@x.test']);
    $user->forceFill(['remember_token' => 'old-token'])->save();
    PushDevice::query()->create(['user_id' => $user->id, 'platform' => 'android', 'token' => 'stolen-phone', 'token_hash' => PushDevice::hash('stolen-phone')]);

    $user->forceFill(['password' => 'a-new-password-1'])->save();

    expect($user->fresh()->getRememberToken())->not->toBe('old-token')
        ->and(PushDevice::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('keeps the person who changed their own password signed in', function () {
    $user = $this->userWithRole('teacher', ['email' => 't@x.test', 'password' => 'old-password-1']);
    $this->actingAs($user)->post(route('password.update'), ['current_password' => 'old-password-1', 'password' => 'new-password-22', 'password_confirmation' => 'new-password-22'])
        ->assertRedirect();
    $this->get(route('dashboard'))->assertOk();
});

it('shows only the last 4 digits of CNIC and bank account on the public salary slip', function () {
    $this->actingAs($this->userWithRole('accountant'));
    Staff::query()->create(['name' => 'Saima', 'designation' => 'Teacher', 'basic_salary' => 30000, 'joining_date' => '2020-01-01',
        'cnic' => '35202-1234567-1', 'bank_name' => 'HBL', 'bank_account' => '00123456789012']);
    $svc = app(PayrollService::class);
    $run = $svc->generate(Carbon::parse('2026-09-01'));
    $svc->finalize($run);
    $slip = $run->payslips()->sole();
    $slip->update(['paid_on' => '2026-10-01', 'payment_method' => 'bank_transfer']);

    $this->get($slip->shareUrl())->assertOk()
        ->assertDontSee('35202-1234567-1')->assertSee('*****-****567-1')
        ->assertDontSee('00123456789012')->assertSee('**********9012');
});

it('never reopens the installer when the installed marker file is lost', function () {
    config(['app.installed' => null]);
    $marker = Installer::markerPath();
    $backup = File::exists($marker) ? File::get($marker) : null;
    File::delete($marker);
    try {
        $this->userWithRole('owner');
        expect(Installer::isInstalled())->toBeTrue()->and(File::exists($marker))->toBeTrue();
    } finally {
        $backup === null ? File::delete($marker) : File::put($marker, $backup);
    }
});

it('does not let users.manage hand out or take over logins with more power', function () {
    $principal = $this->userWithRole('principal');
    $principal->givePermissionTo('users.manage');
    $accountant = $this->userWithRole('accountant');
    $extra = array_diff(Role::findByName('accountant')->permissions->pluck('name')->all(), $principal->getAllPermissions()->pluck('name')->all());
    expect($extra)->not->toBeEmpty();

    $this->actingAs($principal);
    Livewire::test(UsersIndex::class)->assertViewHas('roles', fn ($roles) => ! array_key_exists('accountant', $roles));
    Livewire::test(UsersIndex::class)->call('resetPassword', $accountant->id)->assertForbidden();
    Livewire::test(UsersIndex::class)->call('create')
        ->set('form.name', 'Me again')->set('form.email', 'me2@x.test')->set('form.password', 'password123')->set('form.role', 'accountant')
        ->call('save')->assertHasErrors('form.role');
    expect(User::query()->where('email', 'me2@x.test')->exists())->toBeFalse();
});

it('always sends push credentials to Google only', function () {
    $method = new ReflectionMethod(PushConfig::class, 'normaliseServiceAccount');
    $out = $method->invoke(null, ['project_id' => 'school-1', 'client_email' => 'push@school-1.iam.gserviceaccount.com', 'private_key' => 'k', 'token_uri' => 'https://evil.example/token']);
    expect($out['token_uri'])->toBe('https://oauth2.googleapis.com/token');
});

it('refuses a refund linked to another family\'s charge', function () {
    $this->actingAs($this->userWithRole('owner'));
    $mine = Family::factory()->create();
    $other = Family::factory()->create();
    $charge = FeeCharge::query()->create(['family_id' => $other->id, 'type' => 'fee', 'month' => '2026-09-01', 'description' => 'Security deposit',
        'gross' => 5000, 'amount' => 5000, 'balance' => 0, 'due_date' => '2026-09-10']);

    Livewire::test(FamilyLedger::class, ['family' => $mine])
        ->set('refund', ['type' => 'security_deposit', 'fee_charge_id' => (string) $charge->id, 'amount' => '1000', 'method' => 'cash', 'reference' => '', 'reason' => 'Left', 'paid_on' => now()->toDateString()])
        ->call('saveRefund')->assertHasErrors('refund.fee_charge_id');
});

it('ignores a made-up sort column instead of showing an error page', function () {
    $this->actingAs($this->userWithRole('owner'));
    Livewire::withQueryParams(['sort' => 'no_such_column'])->test(FamiliesIndex::class)->assertOk();
});
