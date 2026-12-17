<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Mail\InvestorStatementMail;
use Modules\Core\Models\Account;
use Modules\Core\Models\Building;
use Modules\Core\Models\Investor;
use Modules\Core\Models\InvestorMail;
use Modules\Core\Models\Organization;
use Modules\Core\Services\InvestorMailer;
use Modules\Core\Services\InvestorService;
use Modules\Core\Services\LedgerService;
use Tests\TestCase;

class InvestorTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $b1;

    private Building $b2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function investor(string $name, array $shares = [], array $extra = []): Investor
    {
        $i = Investor::create($extra + ['name' => $name, 'email' => strtolower($name).'@example.com']);
        if ($shares) {
            app(InvestorService::class)->saveShares($i, $shares);
        }

        return $i->fresh();
    }

    /** Rent / cost in the books for a building (cash side is not what the statement is about). */
    private function book(Building $b, string $kind, float $amount, ?string $date = null): void
    {
        $a = Account::system(['cash', 'rent', 'exp_misc']);
        $income = $kind === 'income';
        app(LedgerService::class)->postManual($date ?? today()->toDateString(), 'test', [
            ['account_id' => $a['cash']->id, 'building_id' => $b->id, 'debit' => $income ? $amount : '', 'credit' => $income ? '' : $amount],
            ['account_id' => ($income ? $a['rent'] : $a['exp_misc'])->id, 'building_id' => $b->id, 'debit' => $income ? '' : $amount, 'credit' => $income ? $amount : ''],
        ], $this->owner);
    }

    private function stmt(Investor $i, ?string $from = null, ?string $to = null): array
    {
        return app(InvestorService::class)->statement($i, now()->parse($from ?? today()->startOfYear()), now()->parse($to ?? today()));
    }

    public function test_a_building_cannot_be_shared_for_more_than_100_percent(): void
    {
        $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 60]]);
        $second = $this->investor('Babul');

        $this->actingAs($this->owner)->put(route('core.investors.update', $second), ['name' => 'Babul', 'email_statements' => 1, 'is_active' => 1, 'shares' => [['building_id' => $this->b1->id, 'share_percent' => 50]]])
            ->assertSessionHasErrors('shares');
        $this->assertSame(0, $second->shares()->count());

        $this->actingAs($this->owner)->put(route('core.investors.update', $second), ['name' => 'Babul', 'email_statements' => 1, 'is_active' => 1, 'shares' => [['building_id' => $this->b1->id, 'share_percent' => 40]]])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $second->shares()->count());
    }

    public function test_shares_are_replaced_and_bad_rows_refused(): void
    {
        $i = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 30], ['building_id' => $this->b2->id, 'share_percent' => 20]]);
        $this->assertSame(2, $i->shares()->count());

        app(InvestorService::class)->saveShares($i, [['building_id' => $this->b2->id, 'share_percent' => 25.5]]);
        $this->assertSame(1, $i->shares()->count());
        $this->assertSame('25.50', $i->shares()->firstOrFail()->share_percent);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(InvestorService::class)->saveShares($i, [['building_id' => $this->b1->id, 'share_percent' => 10], ['building_id' => $this->b1->id, 'share_percent' => 10]]);
    }

    public function test_a_share_of_zero_or_over_100_is_refused(): void
    {
        $i = $this->investor('Anis');
        foreach ([0.001, 101] as $bad) {
            try {
                app(InvestorService::class)->saveShares($i, [['building_id' => $this->b1->id, 'share_percent' => $bad]]);
                $this->fail("$bad accepted");
            } catch (\Illuminate\Validation\ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_the_statement_gives_the_investor_his_part_of_each_buildings_result(): void
    {
        $i = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 40]]);
        $this->book($this->b1, 'income', 10000);
        $this->book($this->b1, 'expense', 3000);
        $this->book($this->b2, 'income', 99999);                                         // a building he does not hold
        $this->book($this->b1, 'income', 5000, today()->subYears(2)->toDateString());    // outside the period

        $s = $this->stmt($i);

        $this->assertCount(1, $s['buildings']);
        $b = $s['buildings'][0];
        $this->assertSame('10000.00', $b['income']);
        $this->assertSame('3000.00', $b['expense']);
        $this->assertSame('7000.00', $b['net']);
        $this->assertSame('4000.00', $b['my_income']);
        $this->assertSame('1200.00', $b['my_expense']);
        $this->assertSame('2800.00', $b['my_net']);
        $this->assertSame('2800.00', $s['totals']['my_net']);
        $this->assertSame('1200.00', $b['expense_lines'][0]['mine']);
    }

    public function test_shares_with_cents_are_rounded_to_the_nearest_paisa(): void
    {
        $i = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 33.33]]);
        $this->book($this->b1, 'income', 100);

        $this->assertSame('33.33', $this->stmt($i)['buildings'][0]['my_income']);
    }

    public function test_an_investor_with_two_buildings_gets_a_total(): void
    {
        $i = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 50], ['building_id' => $this->b2->id, 'share_percent' => 25]]);
        $this->book($this->b1, 'income', 1000);
        $this->book($this->b2, 'income', 2000);
        $this->book($this->b2, 'expense', 400);

        $s = $this->stmt($i);
        $this->assertSame('500.00', $s['buildings'][0]['my_net']);
        $this->assertSame('400.00', $s['buildings'][1]['my_net']);
        $this->assertSame('900.00', $s['totals']['my_net']);
        $this->assertSame('3000.00', $s['totals']['income']);
    }

    public function test_the_portal_shows_an_investor_only_his_own_buildings(): void
    {
        $login = tap(User::factory()->create(), fn ($u) => $u->assignRole('investor'));
        $other = tap(User::factory()->create(), fn ($u) => $u->assignRole('investor'));
        $mine = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 50]], ['user_id' => $login->id]);
        $this->investor('Babul', [['building_id' => $this->b2->id, 'share_percent' => 50]], ['user_id' => $other->id]);
        $this->book($this->b1, 'income', 1000);
        $this->book($this->b2, 'income', 7777);

        $r = $this->actingAs($login)->get(route('core.myinvestments', ['year' => today()->year, 'month' => 'all']))
            ->assertOk()->assertInertia(fn ($p) => $p->component('Core/Investors/Statement'))->inertiaProps();

        $this->assertSame($mine->id, $r['investor']['id']);
        $this->assertTrue($r['portal']);
        $this->assertCount(1, $r['statement']['buildings']);
        $this->assertSame('B1', $r['statement']['buildings'][0]['name']);
        $this->assertSame('500.00', $r['statement']['totals']['my_net']);
        $this->assertStringNotContainsString('7777', json_encode($r));
    }

    public function test_the_investor_cannot_reach_anything_else(): void
    {
        $login = tap(User::factory()->create(), fn ($u) => $u->assignRole('investor'));
        $i = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 50]], ['user_id' => $login->id]);

        $this->actingAs($login)->get(route('core.investors.index'))->assertForbidden();
        $this->actingAs($login)->get(route('core.investors.statement', $i))->assertForbidden();
        $this->actingAs($login)->get(route('core.budget.index'))->assertForbidden();
        $this->actingAs($login)->get(route('core.ledger.trial'))->assertForbidden();
        $this->actingAs($login)->get('/expenses')->assertForbidden();
    }

    public function test_a_login_without_an_investor_record_or_an_inactive_one_sees_nothing(): void
    {
        $login = tap(User::factory()->create(), fn ($u) => $u->assignRole('investor'));
        $this->actingAs($login)->get(route('core.myinvestments'))->assertOk()->assertInertia(fn ($p) => $p->where('investor', null)->where('statement', null));

        $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 50]], ['user_id' => $login->id, 'is_active' => false]);
        $this->actingAs($login)->get(route('core.myinvestments'))->assertOk()->assertInertia(fn ($p) => $p->where('investor', null));
    }

    public function test_only_the_top_manage_investors_and_the_pages_work(): void
    {
        $i = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 50]]);
        $gm = tap(User::factory()->create(), fn ($u) => $u->assignRole('general_manager'));
        $acc = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));

        foreach ([$this->owner, $gm] as $user) {
            $this->actingAs($user)->get(route('core.investors.index'))->assertOk()->assertInertia(fn ($p) => $p->component('Core/Investors/Index')->has('investors', 1));
            $this->actingAs($user)->get(route('core.investors.create'))->assertOk();
            $this->actingAs($user)->get(route('core.investors.edit', $i))->assertOk()->assertInertia(fn ($p) => $p->has('investor.shares', 1));
            $this->actingAs($user)->get(route('core.investors.statement', $i))->assertOk()->assertInertia(fn ($p) => $p->where('portal', false));
        }
        $this->assertFalse($gm->can('core.investors.portal'));
        $this->actingAs($acc)->get(route('core.investors.index'))->assertForbidden();
        $this->actingAs($acc)->post(route('core.investors.store'), ['name' => 'x', 'email_statements' => 1, 'is_active' => 1])->assertForbidden();
    }

    public function test_creating_an_investor_with_a_login_and_shares(): void
    {
        $login = tap(User::factory()->create(), fn ($u) => $u->assignRole('investor'));
        $plain = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $payload = ['name' => 'Anis', 'email' => 'a@example.com', 'email_statements' => 1, 'is_active' => 1, 'shares' => [['building_id' => $this->b1->id, 'share_percent' => 35], ['building_id' => '', 'share_percent' => '']]];

        $this->actingAs($this->owner)->post(route('core.investors.store'), $payload + ['user_id' => $plain->id])->assertSessionHasErrors('user_id');
        $this->assertSame(0, Investor::count());

        $this->actingAs($this->owner)->post(route('core.investors.store'), $payload + ['user_id' => $login->id])->assertSessionHasNoErrors();
        $i = Investor::firstOrFail();
        $this->assertSame($login->id, $i->user_id);
        $this->assertSame(1, $i->shares()->count());

        // one login, one investor
        $this->actingAs($this->owner)->post(route('core.investors.store'), ['name' => 'Other'] + $payload + ['user_id' => $login->id])->assertSessionHasErrors('user_id');

        $this->actingAs($this->owner)->delete(route('core.investors.destroy', $i))->assertRedirect();
        $this->assertSame(0, Investor::count());
        $this->assertDatabaseCount('core_investor_shares', 0);
    }

    public function test_the_monthly_statement_is_mailed_once(): void
    {
        Mail::fake();
        $i = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 50]]);
        $this->book($this->b1, 'income', 1000, today()->subMonthNoOverflow()->startOfMonth()->addDays(3)->toDateString());
        $month = today()->subMonthNoOverflow()->startOfMonth();
        $mailer = app(InvestorMailer::class);

        $this->assertSame(InvestorMailer::SENT, $mailer->send($i, $month));
        $this->assertSame(InvestorMailer::ALREADY, $mailer->send($i, $month));
        Mail::assertSent(InvestorStatementMail::class, 1);
        Mail::assertSent(InvestorStatementMail::class, fn ($m) => $m->hasTo('anis@example.com') && $m->statement['totals']['my_net'] === '500.00');
        $this->assertSame(1, InvestorMail::count());

        $this->assertSame(InvestorMailer::SENT, $mailer->send($i, $month, true));   // asked for again
        $this->assertSame(1, InvestorMail::count());
        Mail::assertSent(InvestorStatementMail::class, 2);

        $this->assertSame(InvestorMailer::NO_EMAIL, $mailer->send($this->investor('Cara', [['building_id' => $this->b2->id, 'share_percent' => 10]], ['email' => null]), $month));
        $this->assertSame(InvestorMailer::NOTHING, $mailer->send($this->investor('Dina'), $month));
    }

    public function test_the_command_mails_active_investors_who_want_it_and_skips_the_rest(): void
    {
        Mail::fake();
        $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 10]]);
        $this->investor('Babul', [['building_id' => $this->b1->id, 'share_percent' => 10]], ['email_statements' => false]);
        $this->investor('Cara', [['building_id' => $this->b1->id, 'share_percent' => 10]], ['is_active' => false]);

        $this->assertSame(0, Artisan::call('investors:send-statements'));
        $this->assertStringContainsString('1 sent', Artisan::output());
        Mail::assertSent(InvestorStatementMail::class, 1);

        Artisan::call('investors:send-statements');
        $this->assertStringContainsString('1 already sent', Artisan::output());
        Mail::assertSent(InvestorStatementMail::class, 1);
    }

    public function test_the_mail_button_reports_what_happened(): void
    {
        Mail::fake();
        $i = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 10]]);
        $no = $this->investor('Nomail', [['building_id' => $this->b2->id, 'share_percent' => 10]], ['email' => null]);

        $this->actingAs($this->owner)->post(route('core.investors.mail', $i), ['year' => today()->year, 'month' => 1])->assertSessionHas('success');
        $this->actingAs($this->owner)->post(route('core.investors.mail', $no), ['year' => today()->year, 'month' => 1])->assertSessionHas('error');
        $this->actingAs($this->owner)->post(route('core.investors.mail', $i), ['year' => today()->year, 'month' => 13])->assertSessionHasErrors('month');
        Mail::assertSent(InvestorStatementMail::class, 1);
    }

    public function test_the_mail_renders_in_both_languages_and_the_words_exist(): void
    {
        $i = $this->investor('Anis', [['building_id' => $this->b1->id, 'share_percent' => 50]]);
        $this->book($this->b1, 'income', 1000);

        foreach (['en', 'bn'] as $lang) {
            $mail = new InvestorStatementMail($i, $this->stmt($i), '2027-01', $lang, 'https://example.test/x');
            $html = $mail->render();
            $this->assertStringContainsString('B1', $html);
            $this->assertStringContainsString('500.00', $html);
            $this->assertStringNotContainsString('investor.', $html);

            $j = json_decode(file_get_contents(resource_path("js/locales/$lang.json")), true);
            $this->assertNotEmpty($j['investors']['title']);
            $this->assertNotEmpty($j['nav']['core']['investors']);
        }
    }
}