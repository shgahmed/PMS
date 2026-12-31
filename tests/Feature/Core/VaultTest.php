<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Core\Models\VaultDocument;
use Modules\Core\Models\VaultVersion;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Services\EscalationService;
use Tests\TestCase;

/** The document vault: papers with dates, every version kept, who may open what, and the expiry alerts. */
class VaultTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private Building $b1;

    private Building $b2;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->staff('building_manager', $this->b1);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function staff(string $role, Building $b): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach($b->id);

        return $u;
    }

    /** A paper with one file, made the way the app makes it. */
    private function doc(?Building $b, array $over = [], ?User $by = null): VaultDocument
    {
        $this->actingAs($by ?? $this->owner)->post(route('core.vault.store'), $over + [
            'building_id' => $b?->id, 'category' => 'insurance', 'title' => 'Fire insurance',
            'remind_days' => 30, 'confidential' => false, 'file' => UploadedFile::fake()->create('policy.pdf', 50, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        return VaultDocument::query()->latest('id')->firstOrFail();
    }

    private function alerts(User $u): Collection
    {
        return $u->notifications()->get()->filter(fn ($n) => $n->data['kind'] === 'vault_expiry')->values();
    }

    public function test_a_document_is_filed_with_its_first_file(): void
    {
        $doc = $this->doc($this->b1, ['reference_no' => 'POL-77', 'issued_on' => '2026-01-01', 'expires_on' => today()->addDays(200)->toDateString()]);

        $this->assertSame($this->b1->id, $doc->building_id);
        $this->assertSame('POL-77', $doc->reference_no);
        $this->assertSame($this->owner->id, $doc->created_by);
        $this->assertSame(1, $doc->versions()->count());
        $version = $doc->versions()->firstOrFail();
        $this->assertSame(1, $version->version_no);
        Storage::disk('local')->assertExists($version->path);

        $this->actingAs($this->owner)->get(route('core.vault.show', $doc))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Core/Vault/Show')->where('document.state', 'valid')->has('versions', 1));
    }

    public function test_only_papers_and_pictures_up_to_the_size_limit_are_taken(): void
    {
        $this->actingAs($this->owner)->post(route('core.vault.store'), [
            'building_id' => $this->b1->id, 'category' => 'deed', 'title' => 'Deed', 'remind_days' => 30, 'confidential' => false,
            'file' => UploadedFile::fake()->create('run.exe', 10),
        ])->assertSessionHasErrors('file');

        $this->actingAs($this->owner)->post(route('core.vault.store'), [
            'building_id' => $this->b1->id, 'category' => 'deed', 'title' => 'Deed', 'remind_days' => 30, 'confidential' => false,
            'file' => UploadedFile::fake()->create('huge.pdf', VaultDocument::MAX_KB + 1, 'application/pdf'),
        ])->assertSessionHasErrors('file');

        $this->actingAs($this->owner)->post(route('core.vault.store'), [
            'building_id' => $this->b1->id, 'category' => 'nonsense', 'title' => 'Deed', 'remind_days' => 30, 'confidential' => false,
            'file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('category');

        $this->actingAs($this->owner)->post(route('core.vault.store'), [
            'building_id' => $this->b1->id, 'category' => 'deed', 'title' => 'Deed', 'remind_days' => 30, 'confidential' => false,
            'issued_on' => '2026-05-01', 'expires_on' => '2026-04-01',
            'file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('expires_on');

        $this->assertSame(0, VaultDocument::count());
    }

    public function test_a_new_version_keeps_the_old_one_and_a_renewal_moves_the_dates(): void
    {
        $doc = $this->doc($this->b1, ['issued_on' => '2026-01-01', 'expires_on' => today()->subDays(3)->toDateString()]);
        $first = $doc->versions()->firstOrFail();
        $this->assertSame('expired', $doc->fresh()->state());

        $this->actingAs($this->owner)->post(route('core.vault.version', $doc), [
            'file' => UploadedFile::fake()->create('policy-2027.pdf', 60, 'application/pdf'),
            'note' => 'renewed for 2027', 'issued_on' => today()->toDateString(), 'expires_on' => today()->addYear()->toDateString(),
        ])->assertSessionHasNoErrors();

        $doc->refresh();
        $this->assertSame([2, 1], $doc->versions()->pluck('version_no')->all());
        Storage::disk('local')->assertExists($first->path);   // the old file is still there
        $this->assertSame('renewed for 2027', $doc->versions()->first()->note);
        $this->assertSame(today()->addYear()->toDateString(), $doc->expires_on->toDateString());
        $this->assertSame('valid', $doc->state());

        // a new scan without dates leaves the dates alone
        $this->actingAs($this->owner)->post(route('core.vault.version', $doc), ['file' => UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        $this->assertSame(today()->addYear()->toDateString(), $doc->fresh()->expires_on->toDateString());
        $this->assertSame(3, $doc->versions()->count());

        $this->actingAs($this->owner)->get(route('core.vault.show', $doc))
            ->assertInertia(fn ($p) => $p->where('versions.0.version_no', 3)->where('versions.2.version_no', 1));
    }

    public function test_a_renewal_cannot_end_before_it_starts(): void
    {
        $doc = $this->doc($this->b1);

        $this->actingAs($this->owner)->post(route('core.vault.version', $doc), [
            'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'), 'issued_on' => '2026-06-01', 'expires_on' => '2026-05-01',
        ])->assertSessionHasErrors('expires_on');

        $this->assertSame(1, $doc->versions()->count());
    }

    public function test_the_state_follows_the_expiry_and_the_reminder_window(): void
    {
        $mk = fn (?string $date, int $remind = 30) => new VaultDocument(['expires_on' => $date, 'remind_days' => $remind]);

        $this->assertSame('none', $mk(null)->state());
        $this->assertSame('expired', $mk(today()->subDay()->toDateString())->state());
        $this->assertSame('expiring', $mk(today()->toDateString())->state());        // today is the last good day
        $this->assertSame('expiring', $mk(today()->addDays(30)->toDateString())->state());
        $this->assertSame('valid', $mk(today()->addDays(31)->toDateString())->state());
        $this->assertSame('expiring', $mk(today()->addDays(31)->toDateString(), 45)->state());   // a longer warning window
    }

    public function test_the_list_filters_and_counts(): void
    {
        $this->doc($this->b1, ['title' => 'Old licence', 'category' => 'licence', 'expires_on' => today()->subDays(10)->toDateString()]);
        $this->doc($this->b1, ['title' => 'Tax 2027', 'category' => 'tax_receipt', 'reference_no' => 'TX-9', 'expires_on' => today()->addDays(10)->toDateString()]);
        $this->doc($this->b2, ['title' => 'Deed B2', 'category' => 'deed']);
        $this->doc(null, ['title' => 'Trade licence HO', 'category' => 'licence', 'expires_on' => today()->addYear()->toDateString()]);

        $get = fn (array $q = []) => $this->actingAs($this->owner)->get(route('core.vault.index', $q))->assertOk()->inertiaProps();

        $all = $get();
        $this->assertCount(4, $all['documents']);
        $this->assertSame(['expired' => 1, 'expiring' => 1, 'valid' => 1, 'none' => 1], $all['counts']);
        $this->assertSame('Old licence', $all['documents'][0]['title']);   // soonest expiry first, no expiry last
        $this->assertSame('Deed B2', $all['documents'][3]['title']);

        $this->assertCount(2, $get(['state' => 'attention'])['documents']);
        $this->assertCount(1, $get(['state' => 'expired'])['documents']);
        $this->assertCount(2, $get(['category' => 'licence'])['documents']);
        $this->assertCount(2, $get(['building_id' => $this->b1->id])['documents']);
        $this->assertCount(1, $get(['building_id' => 'head_office'])['documents']);
        $this->assertSame('Tax 2027', $get(['q' => 'TX-9'])['documents'][0]['title']);
        $this->assertCount(1, $get(['q' => 'Deed'])['documents']);
    }

    public function test_people_open_only_what_their_buildings_and_rank_allow(): void
    {
        $mine = $this->doc($this->b1, ['title' => 'Mine']);
        $other = $this->doc($this->b2, ['title' => 'Other building']);
        $head = $this->doc(null, ['title' => 'Head office paper']);
        $secret = $this->doc($this->b1, ['title' => 'Secret deed', 'confidential' => true]);

        $props = $this->actingAs($this->manager)->get(route('core.vault.index'))->assertOk()->inertiaProps();
        $this->assertSame(['Mine'], array_column($props['documents'], 'title'));

        foreach ([$other, $head, $secret] as $d) {
            $this->actingAs($this->manager)->get(route('core.vault.show', $d))->assertNotFound();
            $this->actingAs($this->manager)->get(route('core.vault.file', [$d, $d->versions()->first()]))->assertNotFound();
            $this->actingAs($this->manager)->delete(route('core.vault.destroy', $d))->assertNotFound();
        }
        $this->actingAs($this->manager)->get(route('core.vault.show', $mine))->assertOk();

        // the owner sees all four
        $this->assertCount(4, $this->actingAs($this->owner)->get(route('core.vault.index'))->inertiaProps()['documents']);
    }

    public function test_a_building_manager_cannot_file_head_office_or_foreign_or_confidential_papers(): void
    {
        $file = fn () => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf');
        $base = ['category' => 'deed', 'title' => 'T', 'remind_days' => 30, 'confidential' => false];

        $this->actingAs($this->manager)->post(route('core.vault.store'), $base + ['building_id' => $this->b2->id, 'file' => $file()])->assertSessionHasErrors('building_id');
        $this->actingAs($this->manager)->post(route('core.vault.store'), $base + ['building_id' => null, 'file' => $file()])->assertSessionHasErrors('building_id');
        $this->assertSame(0, VaultDocument::count());

        // his own building works, but he cannot make it confidential
        $this->actingAs($this->manager)->post(route('core.vault.store'), ['confidential' => true, 'building_id' => $this->b1->id, 'file' => $file()] + $base)->assertSessionHasNoErrors();
        $this->assertFalse(VaultDocument::firstOrFail()->confidential);

        // nor open one up or move it to another building
        $doc = VaultDocument::firstOrFail();
        $this->actingAs($this->owner)->put(route('core.vault.update', $doc), ['building_id' => $this->b1->id, 'confidential' => true] + $base)->assertSessionHasNoErrors();
        $this->assertTrue($doc->fresh()->confidential);
        $this->actingAs($this->manager)->get(route('core.vault.show', $doc))->assertNotFound();   // the owner made it confidential, he cannot see it any more
        $this->actingAs($this->manager)->put(route('core.vault.update', $doc), ['building_id' => $this->b2->id] + $base)->assertNotFound();
    }

    public function test_who_may_use_the_vault_at_all(): void
    {
        $accountant = $this->staff('accountant', $this->b1);
        $guard = $this->staff('guard', $this->b1);
        $doc = $this->doc($this->b1);

        $this->actingAs($accountant)->get(route('core.vault.index'))->assertOk();
        $this->actingAs($accountant)->get(route('core.vault.show', $doc))->assertOk()->assertInertia(fn ($p) => $p->where('canManage', false));
        $this->actingAs($accountant)->get(route('core.vault.create'))->assertForbidden();
        $this->actingAs($accountant)->delete(route('core.vault.destroy', $doc))->assertForbidden();
        $this->actingAs($accountant)->post(route('core.vault.version', $doc), ['file' => UploadedFile::fake()->create('a.pdf', 1, 'application/pdf')])->assertForbidden();

        $this->actingAs($guard)->get(route('core.vault.index'))->assertForbidden();

        auth()->logout();
        $this->get(route('core.vault.index'))->assertRedirect();
    }

    public function test_files_are_served_the_right_way_and_only_for_their_own_document(): void
    {
        $doc = $this->doc($this->b1);
        $pdf = $doc->versions()->firstOrFail();

        $res = $this->actingAs($this->owner)->get(route('core.vault.file', [$doc, $pdf]))->assertOk();
        $this->assertStringContainsString('inline', $res->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));

        // the list offers the newest file to view and to download
        $this->actingAs($this->owner)->post(route('core.vault.version', $doc), ['file' => UploadedFile::fake()->create('newest.pdf', 5, 'application/pdf')])->assertSessionHasNoErrors();
        $newest = $doc->versions()->firstOrFail();
        $file = $this->actingAs($this->owner)->get(route('core.vault.index'))->inertiaProps()['documents'][0]['file'];
        $this->assertSame($newest->id, $file['id']);
        $this->assertTrue($file['pdf']);
        $this->assertStringContainsString('inline', $this->get($file['url'])->assertOk()->headers->get('Content-Disposition'));
        $res = $this->get($file['download_url'])->assertOk();
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('newest.pdf', $res->headers->get('Content-Disposition'));
        $other = $this->doc($this->b2);
        $this->actingAs($this->manager)->get(route('core.vault.file', [$other, $other->versions()->first(), 'download' => 1]))->assertNotFound();

        $word = $this->doc($this->b1, ['file' => UploadedFile::fake()->create('letter.docx', 5, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')]);
        $res = $this->actingAs($this->owner)->get(route('core.vault.file', [$word, $word->versions()->first()]))->assertOk();
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));

        // a version id cannot be borrowed through another document
        $this->actingAs($this->owner)->get(route('core.vault.file', [$word, $pdf]))->assertNotFound();
    }

    public function test_deleting_removes_the_record_and_every_file(): void
    {
        $doc = $this->doc($this->b1);
        $this->actingAs($this->owner)->post(route('core.vault.version', $doc), ['file' => UploadedFile::fake()->create('v2.pdf', 5, 'application/pdf')]);
        $paths = $doc->versions()->pluck('path')->all();
        $this->assertCount(2, $paths);

        $this->actingAs($this->owner)->delete(route('core.vault.destroy', $doc))->assertRedirect(route('core.vault.index'));

        $this->assertSame(0, VaultDocument::count());
        $this->assertSame(0, VaultVersion::count());
        foreach ($paths as $p) {
            Storage::disk('local')->assertMissing($p);
        }
    }

    public function test_the_dashboard_counts_what_needs_renewal(): void
    {
        $this->doc($this->b1, ['expires_on' => today()->subDay()->toDateString()]);
        $this->doc($this->b1, ['expires_on' => today()->addDays(5)->toDateString()]);
        $this->doc($this->b2, ['expires_on' => today()->addDays(5)->toDateString()]);
        $this->doc($this->b1, ['expires_on' => today()->addYear()->toDateString()]);

        $owner = $this->actingAs($this->owner)->get('/dashboard')->viewData('page')['props']['rental']['documents'];
        $this->assertSame(['expired' => 1, 'expiring' => 2], $owner);

        $mine = $this->actingAs($this->manager)->get('/dashboard')->viewData('page')['props']['rental']['documents'];
        $this->assertSame(['expired' => 1, 'expiring' => 1], $mine);

        $guard = $this->staff('guard', $this->b1);
        $this->assertNull($this->actingAs($guard)->get('/dashboard')->viewData('page')['props']['rental']['documents']);
    }

    public function test_the_building_hears_of_papers_to_renew_and_the_owner_of_expired_ones(): void
    {
        $this->doc($this->b1, ['title' => 'Soon', 'expires_on' => today()->addDays(10)->toDateString()]);
        $this->doc($this->b1, ['title' => 'Gone', 'expires_on' => today()->subDays(2)->toDateString()]);

        $r = app(EscalationService::class)->run();
        $this->assertGreaterThan(0, $r['documents']);

        $warn = $this->alerts($this->manager);
        $this->assertCount(1, $warn);
        $this->assertSame('warn', $warn[0]->data['level']);
        $this->assertSame(['count' => 2, 'expired' => 1, 'building' => 'B1'], $warn[0]->data['params']);
        $this->assertStringContainsString('state=attention', $warn[0]->data['url']);

        $top = $this->alerts($this->owner);
        $this->assertCount(1, $top);
        $this->assertSame('critical', $top[0]->data['level']);
        $this->assertSame(1, $top[0]->data['params']['count']);

        // once a week (ISO week key), not twice the same week
        $this->assertSame(0, app(EscalationService::class)->run()['documents']);

        $this->travel(7)->days();
        $this->assertGreaterThan(0, app(EscalationService::class)->run()['documents']);
        $this->travelBack();
    }

    public function test_reminders_cover_a_full_month_even_when_remind_days_is_shorter(): void
    {
        $this->doc($this->b1, [
            'title' => 'Short remind',
            'remind_days' => 7,
            'expires_on' => today()->addDays(20)->toDateString(),
        ]);

        $this->assertGreaterThan(0, app(EscalationService::class)->run()['documents']);
        $this->assertCount(1, $this->alerts($this->manager));
    }

    public function test_a_renewal_fee_is_kept_on_the_paper_and_on_a_new_version(): void
    {
        $doc = $this->doc($this->b1, [
            'category' => 'amc',
            'title' => 'Lift AMC',
            'renewal_fee' => 12000,
            'last_fee_paid_on' => '2026-01-15',
            'expires_on' => today()->addMonths(6)->toDateString(),
        ]);

        $this->assertSame('12000.00', (string) $doc->renewal_fee);
        $this->assertSame('2026-01-15', $doc->last_fee_paid_on?->toDateString());

        $this->actingAs($this->owner)->post(route('core.vault.version', $doc), [
            'file' => UploadedFile::fake()->create('renewed.pdf', 10, 'application/pdf'),
            'renewal_fee' => 15000,
            'last_fee_paid_on' => today()->toDateString(),
            'fee_notes' => 'Paid at lift office',
            'expires_on' => today()->addYear()->toDateString(),
        ])->assertSessionHasNoErrors();

        $doc->refresh();
        $this->assertSame('15000.00', (string) $doc->renewal_fee);
        $this->assertSame(today()->toDateString(), $doc->last_fee_paid_on?->toDateString());
        $this->assertSame('Paid at lift office', $doc->fee_notes);
    }

    public function test_the_old_documents_address_leads_to_the_vault(): void
    {
        $this->actingAs($this->owner)->get(route('core.documents.index'))->assertRedirect(route('core.vault.index'));
        $this->actingAs($this->staff('guard', $this->b1))->get(route('core.documents.index'))->assertForbidden();

        // The older permission alone still opens its shortcuts, and never the vault.
        $legacy = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo('core.documents.manage'));
        $this->actingAs($legacy)->get(route('core.documents.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Core/Documents/Index')->where('canContracts', false));
        $this->actingAs($legacy)->get(route('core.vault.index'))->assertForbidden();
    }

    public function test_the_list_sums_up_every_group(): void
    {
        $this->doc($this->b1, ['category' => 'government', 'title' => 'Holding tax', 'renewal_fee' => 500, 'expires_on' => today()->addDays(5)->toDateString()]);
        $this->doc($this->b2, ['category' => 'licence', 'title' => 'Licence', 'renewal_fee' => 250]);
        $this->doc($this->b1, ['category' => 'other', 'title' => 'Misc']);
        $this->doc($this->b1, ['category' => 'deed', 'title' => 'Secret', 'renewal_fee' => 900, 'confidential' => true]);

        $sum = fn (User $u, array $q = []) => collect($this->actingAs($u)->get(route('core.vault.index', $q))->assertOk()->inertiaProps()['groups'])->keyBy('key');

        $all = $sum($this->owner, ['group' => 'amc', 'state' => 'expired']);
        $this->assertSame(2, $all['government']['total']);
        $this->assertSame(1, $all['government']['attention']);
        $this->assertEquals(750, $all['government']['fees']);
        $this->assertSame(1, $all['other']['total']);
        $this->assertSame(0, $all['amc']['total']);

        $this->assertEquals(500, $sum($this->owner, ['building_id' => $this->b1->id])['government']['fees']);

        $mine = $sum($this->manager);
        $this->assertSame(1, $mine['government']['total']);
        $this->assertSame(0, $mine['property']['total']);

        $other = $this->actingAs($this->owner)->get(route('core.vault.index', ['group' => 'other']))->assertOk()->inertiaProps();
        $this->assertSame(['Misc'], array_column($other['documents'], 'title'));
    }

    public function test_a_confidential_paper_is_never_counted_for_the_buildings_people(): void
    {
        $this->doc($this->b1, ['title' => 'Secret', 'confidential' => true, 'expires_on' => today()->subDay()->toDateString()]);
        $this->doc($this->b1, ['title' => 'Long way off', 'expires_on' => today()->addYear()->toDateString()]);

        app(EscalationService::class)->run();

        $this->assertCount(0, $this->alerts($this->manager));
        $this->assertCount(1, $this->alerts($this->owner));
    }

    public function test_head_office_papers_are_told_to_the_owner_only(): void
    {
        $this->doc(null, ['title' => 'HO licence', 'expires_on' => today()->addDays(3)->toDateString()]);

        app(EscalationService::class)->run();

        $this->assertCount(0, $this->alerts($this->manager));
        $top = $this->alerts($this->owner);
        $this->assertCount(1, $top);
        $this->assertSame('warn', $top[0]->data['level']);   // nobody at a building to tell: the owner hears it as an ordinary warning
    }

    public function test_papers_without_an_expiry_or_far_from_it_raise_nothing(): void
    {
        $this->doc($this->b1, ['title' => 'Deed']);
        $this->doc($this->b1, ['title' => 'Later', 'expires_on' => today()->addDays(200)->toDateString()]);

        $this->assertSame(0, app(EscalationService::class)->run()['documents']);
    }

    public function test_the_alert_words_exist_in_both_languages(): void
    {
        foreach (['en', 'bn'] as $locale) {
            $json = json_decode(file_get_contents(resource_path("js/locales/$locale.json")), true);
            $this->assertNotEmpty($json['alerts']['kind']['vault_expiry']['warn']);
            $this->assertNotEmpty($json['alerts']['kind']['vault_expiry']['critical']);
            foreach (VaultDocument::CATEGORIES as $c) {
                $this->assertNotEmpty($json['vault']['cat'][$c] ?? null, "$locale category $c");
            }
            $this->assertNotSame("escalation_vault_expiry", __('messages.escalation_vault_expiry', [], $locale));
        }
    }
}
