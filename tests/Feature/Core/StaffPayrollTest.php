<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Payroll;
use Modules\Core\Models\PayrollLine;
use Modules\Core\Models\Staff;
use Modules\Core\Models\StaffAdvance;
use Modules\Core\Models\StaffAttendance;
use Modules\Core\Services\PayrollService;
use Tests\TestCase;

class StaffPayrollTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $accountant;

    private User $caretaker;

    private Building $b1;

    private Building $b2;

    private PayrollService $payroll;

    private string $month;      // the month we pay (last month)

    private string $older;      // the month before

    private Carbon $first;

    private int $days;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->user('building_manager', [$this->b1]);
        $this->accountant = $this->user('accountant', [$this->b1]);
        $this->caretaker = $this->user('caretaker', [$this->b1]);

        $this->first = now()->startOfMonth()->subMonthNoOverflow();
        $this->month = $this->first->format('Y-m');
        $this->older = $this->first->copy()->subMonthNoOverflow()->format('Y-m');
        $this->days = $this->first->daysInMonth;

        $this->payroll = app(PayrollService::class);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function user(string $role, array $buildings): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach(collect($buildings)->pluck('id'));

        return $u;
    }

    /** Monthly salary of 1000 per day of the month, so every day is a round number. */
    private function staff(array $attrs = []): Staff
    {
        $n = ++$this->seq;

        return Staff::create($attrs + [
            'code' => sprintf('EMP-%04d', $n), 'name' => "Staff $n", 'designation' => 'caretaker', 'building_id' => $this->b1->id,
            'joined_on' => '2020-01-01', 'is_active' => true, 'salary_type' => 'monthly', 'base_salary' => $this->days * 1000, 'pay_method' => 'cash',
        ]);
    }

    private function mark(Staff $s, int $day, string $status, ?string $month = null): void
    {
        StaffAttendance::create(['staff_id' => $s->id, 'date' => ($month ? Carbon::createFromFormat('!Y-m', $month) : $this->first)->copy()->day($day)->toDateString(), 'status' => $status]);
    }

    private function sheet(?string $month = null, ?Building $b = null): Payroll
    {
        return $this->payroll->generate($month ?? $this->month, ($b ?? $this->b1)->id, $this->accountant);
    }

    private function line(Payroll $p, Staff $s): PayrollLine
    {
        return PayrollLine::where('payroll_id', $p->id)->where('staff_id', $s->id)->firstOrFail();
    }

    // ---- staff records ----------------------------------------------------------------------

    public function test_a_manager_adds_staff_but_cannot_set_salary(): void
    {
        $this->actingAs($this->manager)->post('/staff', [
            'name' => 'Rahim', 'department' => 'security', 'designation' => 'guard', 'building_id' => $this->b1->id, 'joined_on' => '2026-01-01', 'is_active' => true,
            'salary_type' => 'monthly', 'base_salary' => 99999, 'pay_method' => 'bkash',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $s = Staff::firstOrFail();
        $this->assertSame('EMP-0001', $s->code);
        $this->assertEquals(0, $s->base_salary);   // salary is for payroll users only

        $this->actingAs($this->accountant)->put("/staff/{$s->id}", [
            'name' => 'Rahim', 'department' => 'security', 'designation' => 'guard', 'building_id' => $this->b1->id, 'joined_on' => '2026-01-01', 'is_active' => true,
            'salary_type' => 'monthly', 'base_salary' => 12000, 'pay_adjustment' => 500, 'pay_deduction' => 200, 'pay_method' => 'bkash', 'pay_account' => '017',
        ])->assertSessionHasNoErrors();
        $this->assertEquals(12000, $s->fresh()->base_salary);
        $this->assertEquals(500, $s->fresh()->pay_adjustment);
        $this->assertEquals(200, $s->fresh()->pay_deduction);

        // a manager editing the record later does not wipe the salary
        $this->actingAs($this->manager)->put("/staff/{$s->id}", [
            'name' => 'Rahim U', 'department' => 'security', 'designation' => 'guard', 'building_id' => $this->b1->id, 'joined_on' => '2026-01-01', 'is_active' => true,
            'base_salary' => 1, 'pay_adjustment' => 1, 'pay_deduction' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertEquals(12000, $s->fresh()->base_salary);
        $this->assertEquals(500, $s->fresh()->pay_adjustment);
        $this->assertEquals(200, $s->fresh()->pay_deduction);
        $this->assertSame('Rahim U', $s->fresh()->name);
    }

    public function test_salary_is_hidden_from_users_who_cannot_run_payroll(): void
    {
        $this->staff();

        $asManager = $this->actingAs($this->manager)->get('/staff')->assertOk()->viewData('page')['props'];
        $this->assertNull($asManager['staff']['data'][0]['salary']);

        $asAccountant = $this->actingAs($this->accountant)->get('/staff')->assertOk()->viewData('page')['props'];
        $this->assertEquals($this->days * 1000, $asAccountant['staff']['data'][0]['salary']);
    }

    public function test_building_and_head_office_limits(): void
    {
        $payload = ['name' => 'X', 'department' => 'security', 'designation' => 'guard', 'joined_on' => '2026-01-01', 'is_active' => true];

        $this->actingAs($this->manager)->post('/staff', $payload + ['building_id' => $this->b2->id])->assertForbidden();
        $this->actingAs($this->manager)->post('/staff', $payload + ['building_id' => null])->assertForbidden();
        $this->actingAs($this->owner)->post('/staff', $payload + ['building_id' => null, 'salary_type' => 'monthly', 'base_salary' => 0, 'pay_method' => 'cash'])->assertSessionHasNoErrors();
    }

    public function test_pages_need_the_staff_permission(): void
    {
        $this->actingAs($this->caretaker)->get('/staff')->assertForbidden();
        $this->actingAs($this->manager)->get('/staff')->assertOk();
        $this->actingAs($this->manager)->get('/staff/attendance')->assertOk();
        $this->actingAs($this->manager)->get('/staff/payroll')->assertForbidden();
        $this->actingAs($this->manager)->get('/staff/advances')->assertForbidden();
        $this->actingAs($this->accountant)->get('/staff/payroll')->assertOk();
        $this->actingAs($this->accountant)->get('/staff/advances')->assertOk();
    }

    public function test_leaving_marks_inactive_and_history_prevents_deleting(): void
    {
        $s = $this->staff();
        $this->mark($s, 3, 'present');
        $fresh = $this->staff();

        $this->actingAs($this->manager)->delete("/staff/{$s->id}");
        $this->assertTrue(Staff::whereKey($s->id)->exists());
        $this->assertFalse($s->fresh()->is_active);
        $this->assertNotNull($s->fresh()->left_on);

        $this->actingAs($this->manager)->delete("/staff/{$fresh->id}");
        $this->assertNull(Staff::find($fresh->id));
    }

    // ---- attendance -------------------------------------------------------------------------

    public function test_attendance_is_saved_updated_and_cleared(): void
    {
        $s = $this->staff();
        $date = today()->toDateString();
        $post = fn (array $r) => $this->actingAs($this->manager)->post('/staff/attendance', ['building_id' => $this->b1->id, 'date' => $date, 'records' => [$r + ['staff_id' => $s->id]]]);

        $post(['status' => 'late', 'check_in' => '09:30'])->assertSessionHasNoErrors();
        $this->assertSame('late', StaffAttendance::firstOrFail()->status);

        $post(['status' => 'present'])->assertSessionHasNoErrors();
        $this->assertSame(1, StaffAttendance::count());   // updated, not duplicated
        $this->assertSame('present', StaffAttendance::first()->status);

        $post(['status' => ''])->assertSessionHasNoErrors();
        $this->assertSame(0, StaffAttendance::count());
    }

    public function test_attendance_rejects_future_dates_and_other_buildings(): void
    {
        $s = $this->staff();
        $other = $this->staff(['building_id' => $this->b2->id]);

        $this->actingAs($this->manager)->post('/staff/attendance', [
            'building_id' => $this->b1->id, 'date' => today()->addDay()->toDateString(), 'records' => [['staff_id' => $s->id, 'status' => 'present']],
        ])->assertSessionHasErrors('date');

        $this->actingAs($this->manager)->post('/staff/attendance', [
            'building_id' => $this->b2->id, 'date' => today()->toDateString(), 'records' => [['staff_id' => $other->id, 'status' => 'present']],
        ])->assertForbidden();

        // somebody else's staff smuggled into our building's sheet
        $this->actingAs($this->manager)->post('/staff/attendance', [
            'building_id' => $this->b1->id, 'date' => today()->toDateString(), 'records' => [['staff_id' => $other->id, 'status' => 'present']],
        ])->assertForbidden();
        $this->assertSame(0, StaffAttendance::count());
    }

    public function test_sheet_lists_only_people_employed_that_day(): void
    {
        $this->staff(['name' => 'Old hand']);
        $this->staff(['name' => 'Future joiner', 'joined_on' => today()->addDays(5)->toDateString()]);
        $this->staff(['name' => 'Gone', 'left_on' => today()->subDays(3)->toDateString(), 'is_active' => false]);

        $rows = $this->actingAs($this->manager)->get('/staff/attendance?building_id='.$this->b1->id)->viewData('page')['props']['rows'];
        $this->assertSame(['Old hand'], collect($rows)->pluck('name')->all());
    }

    public function test_month_summary_counts_the_statuses(): void
    {
        $s = $this->staff();
        $this->mark($s, 1, 'present');
        $this->mark($s, 2, 'absent');
        $this->mark($s, 3, 'leave');

        $rows = $this->actingAs($this->manager)->get("/staff/attendance/summary?building_id={$this->b1->id}&month={$this->month}")->assertOk()->viewData('page')['props']['rows'];
        $this->assertSame(1, $rows[0]['present']);
        $this->assertSame(1, $rows[0]['absent']);
        $this->assertSame(1, $rows[0]['leave']);
        $this->assertSame($this->days - 3, $rows[0]['unmarked']);
    }

    // ---- salary calculation -----------------------------------------------------------------

    public function test_full_month_with_no_marks_pays_the_full_salary(): void
    {
        $s = $this->staff();
        $line = $this->line($this->sheet(), $s);

        $this->assertEquals($this->days * 1000, $line->earned);
        $this->assertEquals($this->days * 1000, $line->net);
        $this->assertEquals($this->days, $line->unmarked_days);
    }

    public function test_staff_adjustment_is_added_and_deduction_is_taken_from_salary(): void
    {
        $s = $this->staff(['pay_adjustment' => 1500, 'pay_deduction' => 400]);
        $line = $this->line($this->sheet(), $s);

        $this->assertEquals(1500, $line->adjustment);
        $this->assertEquals(400, $line->staff_deduction);
        $this->assertEquals($this->days * 1000 + 1500 - 400, $line->net);
    }

    public function test_absence_and_half_days_reduce_a_monthly_salary(): void
    {
        $s = $this->staff();
        $this->mark($s, 1, 'absent');
        $this->mark($s, 2, 'absent');
        $this->mark($s, 3, 'half_day');
        $this->mark($s, 4, 'late');
        $this->mark($s, 5, 'leave');   // paid

        $line = $this->line($this->sheet(), $s);

        $this->assertEquals(2.5, $line->absent_days);
        $this->assertEquals($this->days * 1000 - 2500, $line->earned);
        $this->assertEquals(1, $line->leave_days);
    }

    public function test_daily_wage_counts_only_days_worked(): void
    {
        $s = $this->staff(['salary_type' => 'daily', 'base_salary' => 800]);
        foreach (range(1, 10) as $d) {
            $this->mark($s, $d, 'present');
        }
        $this->mark($s, 11, 'late');
        $this->mark($s, 12, 'half_day');
        $this->mark($s, 13, 'absent');
        $this->mark($s, 14, 'leave');   // not paid for a daily worker

        $line = $this->line($this->sheet(), $s);

        $this->assertEquals(8000 + 800 + 400, $line->earned);   // 11.5 days
    }

    public function test_joining_or_leaving_mid_month_is_prorated(): void
    {
        $joined = $this->staff(['joined_on' => $this->first->copy()->day(11)->toDateString()]);
        $left = $this->staff(['left_on' => $this->first->copy()->day(10)->toDateString(), 'is_active' => false]);
        $before = $this->staff(['left_on' => $this->first->copy()->subDay()->toDateString(), 'is_active' => false]);
        $after = $this->staff(['joined_on' => $this->first->copy()->addMonth()->toDateString()]);

        $sheet = $this->sheet();

        $this->assertEquals(($this->days - 10) * 1000, $this->line($sheet, $joined)->earned);
        $this->assertEquals(10 * 1000, $this->line($sheet, $left)->earned);
        $this->assertSame(2, $sheet->lines()->count());   // left before the month / joins after it: not on the sheet
        $this->assertNull(PayrollLine::where('staff_id', $before->id)->first());
        $this->assertNull(PayrollLine::where('staff_id', $after->id)->first());
    }

    public function test_a_sheet_needs_staff_a_valid_month_and_is_unique(): void
    {
        try {
            $this->sheet();
            $this->fail('no staff');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('building_id', $e->errors());
        }

        $this->staff();
        $this->sheet();

        try {
            $this->sheet();
            $this->fail('duplicate');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('month', $e->errors());
        }

        try {
            $this->payroll->generate(now()->addMonth()->format('Y-m'), $this->b1->id, $this->accountant);
            $this->fail('future');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('month', $e->errors());
        }

        $this->expectException(ValidationException::class);
        $this->payroll->generate('2026-13', $this->b1->id, $this->accountant);
    }

    public function test_head_office_sheet_is_for_owner_only(): void
    {
        $this->staff(['building_id' => null]);

        $this->actingAs($this->accountant)->post('/staff/payroll', ['month' => $this->month, 'building_id' => null])->assertSessionHasErrors('building_id');
        $this->actingAs($this->owner)->post('/staff/payroll', ['month' => $this->month, 'building_id' => null])->assertSessionHasNoErrors();
        $this->assertSame('ho', Payroll::firstOrFail()->scope);
    }

    // ---- editing the sheet ------------------------------------------------------------------

    public function test_bonus_and_deductions_change_the_net_and_survive_a_recalculation(): void
    {
        $s = $this->staff();
        $sheet = $this->sheet();
        $line = $this->line($sheet, $s);

        $this->payroll->updateLine($line, ['bonus' => 3000, 'other_deduction' => 500, 'note' => 'fine']);
        $this->assertEquals($this->days * 1000 + 2500, $line->fresh()->net);

        $this->mark($s, 1, 'absent');   // attendance changes afterwards
        $this->payroll->recalculate($sheet);

        $line = $line->fresh();
        $this->assertEquals(3000, $line->bonus);
        $this->assertEquals(500, $line->other_deduction);
        $this->assertSame('fine', $line->note);
        $this->assertEquals(($this->days - 1) * 1000 + 2500, $line->net);
    }

    public function test_eid_bonus_is_a_percentage_of_the_monthly_salary(): void
    {
        $monthly = $this->staff();
        $daily = $this->staff(['salary_type' => 'daily', 'base_salary' => 1000]);
        foreach (range(1, 10) as $d) {
            $this->mark($daily, $d, 'present');
        }
        $sheet = $this->sheet();

        $this->payroll->bonusAll($sheet, 50);

        $this->assertEquals($this->days * 500, $this->line($sheet, $monthly)->bonus);
        $this->assertEquals(5000, $this->line($sheet, $daily)->bonus);   // half of what the daily worker earned
    }

    public function test_a_negative_net_cannot_be_finalised(): void
    {
        $s = $this->staff();
        $sheet = $this->sheet();
        $this->payroll->updateLine($this->line($sheet, $s), ['bonus' => 0, 'other_deduction' => $this->days * 1000 + 1]);

        try {
            $this->payroll->finalize($sheet, $this->accountant);
            $this->fail('negative net');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame('draft', $sheet->fresh()->status);
    }

    public function test_a_final_sheet_is_locked_until_it_is_re_opened(): void
    {
        $s = $this->staff();
        $sheet = $this->sheet();
        $this->payroll->finalize($sheet, $this->accountant);

        foreach ([
            fn () => $this->payroll->updateLine($this->line($sheet, $s), ['bonus' => 1, 'other_deduction' => 0]),
            fn () => $this->payroll->recalculate($sheet),
            fn () => $this->payroll->bonusAll($sheet, 10),
            fn () => $this->payroll->delete($sheet),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('sheet should be locked');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('status', $e->errors());
            }
        }

        $this->payroll->reopen($sheet);
        $this->payroll->updateLine($this->line($sheet, $s), ['bonus' => 1, 'other_deduction' => 0]);
        $this->assertEquals(1, $this->line($sheet, $s)->bonus);
    }

    // ---- payment ----------------------------------------------------------------------------

    public function test_paying_a_line_books_a_salary_expense(): void
    {
        $s = $this->staff();
        $sheet = $this->sheet();
        $line = $this->line($sheet, $s);
        $pay = ['method' => 'bkash', 'date' => today()->toDateString()];

        try {
            $this->payroll->pay($line, $pay, $this->accountant);
            $this->fail('draft sheets cannot be paid');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->payroll->finalize($sheet, $this->accountant);
        $this->payroll->pay($line, $pay, $this->accountant);

        $expense = Expense::firstOrFail();
        $this->assertSame('approved', $expense->status);
        $this->assertSame($this->b1->id, $expense->building_id);
        $this->assertSame('Staff & Salary', $expense->category->name);
        $this->assertEquals($this->days * 1000, $expense->amount);
        $this->assertSame('paid', $sheet->fresh()->status);   // the only line was paid
        $this->assertSame($expense->id, $line->fresh()->expense_id);

        try {
            $this->payroll->pay($line, $pay, $this->accountant);
            $this->fail('paid twice');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame(1, Expense::count());

        try {
            $this->payroll->reopen($sheet);
            $this->fail('cannot re-open a paid sheet');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
    }

    public function test_sheet_is_paid_only_when_every_line_is_paid(): void
    {
        $a = $this->staff();
        $b = $this->staff();
        $sheet = $this->sheet();
        $this->payroll->finalize($sheet, $this->accountant);
        $pay = ['method' => 'cash', 'date' => today()->toDateString()];

        $this->payroll->pay($this->line($sheet, $a), $pay, $this->accountant);
        $this->assertSame('final', $sheet->fresh()->status);

        $this->payroll->pay($this->line($sheet, $b), $pay, $this->accountant);
        $this->assertSame('paid', $sheet->fresh()->status);
    }

    public function test_payment_method_must_be_a_real_one_and_not_petty_cash(): void
    {
        $this->staff();
        $sheet = $this->sheet();
        $this->payroll->finalize($sheet, $this->accountant);

        $this->expectException(ValidationException::class);
        $this->payroll->pay($sheet->lines()->first(), ['method' => 'petty_cash', 'date' => today()->toDateString()], $this->accountant);
    }

    // ---- advances ---------------------------------------------------------------------------

    private function advance(Staff $s, float $amount, float $installment = 0): StaffAdvance
    {
        return $this->payroll->giveAdvance($s, ['date' => today()->toDateString(), 'amount' => $amount, 'installment' => $installment, 'reason' => 'Medical', 'method' => 'cash'], $this->accountant);
    }

    public function test_an_advance_is_paid_out_as_an_expense(): void
    {
        $s = $this->staff();
        $adv = $this->advance($s, 5000, 2000);

        $this->assertEquals(5000, $adv->amount);
        $expense = Expense::findOrFail($adv->expense_id);
        $this->assertEquals(5000, $expense->amount);
        $this->assertSame('approved', $expense->status);
        $this->assertSame($this->b1->id, $expense->building_id);
    }

    public function test_advances_are_taken_back_in_instalments(): void
    {
        $s = $this->staff();
        $this->advance($s, 5000, 2000);

        $older = $this->sheet($this->older);
        $this->assertEquals(2000, $this->line($older, $s)->advance_deduction);
        $this->assertEquals($this->days * 1000 - 2000, $this->line($older, $s)->net);

        // a draft has not recovered anything yet
        $this->assertSame(500000, $this->payroll->advanceOutstanding($s->id)['outstanding_cents']);

        $this->payroll->finalize($older, $this->accountant);
        $this->assertSame(300000, $this->payroll->advanceOutstanding($s->id)['outstanding_cents']);

        $newer = $this->sheet();
        $this->assertEquals(2000, $this->line($newer, $s)->advance_deduction);
        $this->payroll->finalize($newer, $this->accountant);
        $this->assertSame(100000, $this->payroll->advanceOutstanding($s->id)['outstanding_cents']);
    }

    public function test_re_opening_a_sheet_gives_the_advance_balance_back(): void
    {
        $s = $this->staff();
        $this->advance($s, 5000, 2000);
        $sheet = $this->sheet();
        $this->payroll->finalize($sheet, $this->accountant);
        $this->assertSame(300000, $this->payroll->advanceOutstanding($s->id)['outstanding_cents']);

        $this->payroll->reopen($sheet);

        $this->assertSame(500000, $this->payroll->advanceOutstanding($s->id)['outstanding_cents']);
    }

    public function test_the_advance_deduction_never_exceeds_what_the_person_earns(): void
    {
        $s = $this->staff(['base_salary' => 3000]);
        $this->advance($s, 50000);   // no instalment: "all at once"

        $line = $this->line($this->sheet(), $s);

        $this->assertEquals(3000, $line->advance_deduction);
        $this->assertEquals(0, $line->net);
    }

    public function test_the_deduction_can_be_changed_but_not_above_what_is_owed(): void
    {
        $s = $this->staff();
        $this->advance($s, 5000, 2000);
        $sheet = $this->sheet();
        $line = $this->line($sheet, $s);

        $this->payroll->updateLine($line, ['bonus' => 0, 'other_deduction' => 0, 'advance_deduction' => 5000]);
        $this->assertEquals(5000, $line->fresh()->advance_deduction);

        $this->expectException(ValidationException::class);
        $this->payroll->updateLine($line, ['bonus' => 0, 'other_deduction' => 0, 'advance_deduction' => 5001]);
    }

    public function test_a_recovered_advance_cannot_be_cancelled_but_a_fresh_one_can(): void
    {
        $s = $this->staff();
        $fresh = $this->advance($s, 1000);

        $this->actingAs($this->accountant)->post("/staff/advances/{$fresh->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $fresh->fresh()->status);
        $this->assertSame('cancelled', Expense::findOrFail($fresh->expense_id)->status);

        $used = $this->advance($s, 4000, 1000);
        $this->payroll->finalize($this->sheet(), $this->accountant);

        $this->actingAs($this->accountant)->post("/staff/advances/{$used->id}/cancel")->assertSessionHasErrors('status');
        $this->assertSame('active', $used->fresh()->status);
    }

    public function test_an_advance_for_someone_who_left_is_refused(): void
    {
        $s = $this->staff(['is_active' => false, 'left_on' => today()->subDay()->toDateString()]);

        $this->expectException(ValidationException::class);
        $this->advance($s, 100);
    }

    public function test_advance_form_rules(): void
    {
        $s = $this->staff();
        $other = $this->staff(['building_id' => $this->b2->id]);
        $payload = ['date' => today()->toDateString(), 'amount' => 1000, 'method' => 'cash'];

        $this->actingAs($this->manager)->post('/staff/advances', $payload + ['staff_id' => $s->id])->assertForbidden();
        $this->actingAs($this->accountant)->post('/staff/advances', $payload + ['staff_id' => $s->id])->assertSessionHasNoErrors();
        $this->actingAs($this->accountant)->post('/staff/advances', $payload + ['staff_id' => $other->id])->assertNotFound();   // not their building
        $this->actingAs($this->accountant)->post('/staff/advances', ['method' => 'petty_cash', 'staff_id' => $s->id] + $payload)->assertSessionHasErrors('method');
    }

    // ---- http access ------------------------------------------------------------------------

    public function test_sheets_of_other_buildings_are_not_visible(): void
    {
        $this->staff(['building_id' => $this->b2->id]);
        $b2Sheet = $this->payroll->generate($this->month, $this->b2->id, $this->owner);

        $this->actingAs($this->accountant)->get("/staff/payroll/{$b2Sheet->id}")->assertForbidden();
        $this->actingAs($this->accountant)->post("/staff/payroll/{$b2Sheet->id}/finalize")->assertForbidden();
        $this->actingAs($this->owner)->get("/staff/payroll/{$b2Sheet->id}")->assertOk();

        $list = $this->actingAs($this->accountant)->get('/staff/payroll')->viewData('page')['props']['sheets']['data'];
        $this->assertSame([], $list);
    }

    public function test_the_whole_sheet_flow_through_the_pages(): void
    {
        $s = $this->staff();
        $this->actingAs($this->accountant);

        $this->post('/staff/payroll', ['month' => $this->month, 'building_id' => $this->b1->id])->assertRedirect();
        $sheet = Payroll::firstOrFail();
        $line = $this->line($sheet, $s);

        $this->get("/staff/payroll/{$sheet->id}")->assertOk();
        $this->put("/staff/payroll/lines/{$line->id}", ['bonus' => 1000, 'other_deduction' => 0, 'advance_deduction' => 0])->assertSessionHasNoErrors();
        $this->post("/staff/payroll/{$sheet->id}/bonus", ['percent' => 10])->assertSessionHasNoErrors();
        $this->post("/staff/payroll/{$sheet->id}/recalculate")->assertSessionHasNoErrors();
        $this->post("/staff/payroll/{$sheet->id}/finalize")->assertSessionHasNoErrors();
        $this->post("/staff/payroll/lines/{$line->id}/pay", ['method' => 'bank', 'date' => today()->toDateString()])->assertSessionHasNoErrors();

        $this->assertSame('paid', $sheet->fresh()->status);
        $this->assertEquals($this->days * 1100, Expense::firstOrFail()->amount);   // salary + 10% bonus
        $this->post("/staff/payroll/{$sheet->id}/reopen")->assertSessionHasErrors('status');
    }

    public function test_a_draft_sheet_can_be_deleted_and_made_again(): void
    {
        $this->staff();
        $sheet = $this->sheet();

        $this->actingAs($this->accountant)->delete("/staff/payroll/{$sheet->id}")->assertRedirect();
        $this->assertSame(0, Payroll::count());
        $this->assertSame(0, PayrollLine::count());

        $this->sheet();
        $this->assertSame(1, Payroll::count());
    }
}
