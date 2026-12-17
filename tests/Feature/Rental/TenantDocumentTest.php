<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Core\Services\Sms\SmsGateway;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\TenantDocument;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

class DocSpyGateway implements SmsGateway
{
    /** @var list<array{to: string, body: string}> */
    public static array $sent = [];

    public function name(): string
    {
        return 'spy';
    }

    public function send(string $to, string $body): ?string
    {
        self::$sent[] = ['to' => $to, 'body' => $body];

        return null;
    }
}

class TenantDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $otherManager;

    private User $caretaker;

    private User $guard;

    private Building $b1;

    private Building $b2;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);
        Storage::fake('local');
        DocSpyGateway::$sent = [];
        $this->app->bind(SmsGateway::class, DocSpyGateway::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->staff('building_manager', $this->b1);
        $this->otherManager = $this->staff('building_manager', $this->b2);
        $this->caretaker = $this->staff('caretaker', $this->b1);
        $this->guard = $this->staff('guard', $this->b1);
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

    private function lease(?Building $b = null): Lease
    {
        $b ??= $this->b1;
        $n = ++$this->seq;
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => "Tenant $n", 'phone' => '0170001'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);

        return Lease::create([
            'lease_no' => "LS-D$n", 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(2)->startOfMonth()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => 'active',
        ]);
    }

    private function png(string $name = 'nid.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 200, 120);
    }

    /** A file whose content is what it is, whatever its name says (the fake() helpers only trust the name). */
    private function realFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    private function staffUpload(User $by, Tenant $t, ?UploadedFile $file = null, array $over = [])
    {
        return $this->actingAs($by)->post(route('rental.tenants.documents.store', $t), $over + ['type' => 'nid', 'title' => 'Front', 'file' => $file ?? $this->png()]);
    }

    private function portalLogin(Tenant $t): void
    {
        \Illuminate\Support\Facades\Cache::flush();   // forget the one-code-a-minute limit of an earlier login in the same test
        $this->post('/portal/login/code', ['phone' => $t->phone]);
        preg_match('/\b(\d{6})\b/', end(DocSpyGateway::$sent)['body'], $m);
        $this->post('/portal/login/verify', ['phone' => $t->phone, 'code' => $m[1]])->assertSessionHasNoErrors();
    }

    private function portalUpload(?UploadedFile $file = null, array $over = [])
    {
        return $this->post('/portal/documents', $over + ['type' => 'photo', 'file' => $file ?? $this->png('me.png')]);
    }

    // ---- staff ------------------------------------------------------------------------------

    public function test_staff_add_a_document_which_is_accepted_at_once_and_kept_privately(): void
    {
        $t = $this->lease()->tenant;

        $this->staffUpload($this->manager, $t)->assertSessionHasNoErrors();

        $d = TenantDocument::firstOrFail();
        $this->assertSame('verified', $d->status);
        $this->assertSame('staff', $d->source);
        $this->assertSame($this->manager->id, $d->uploaded_by);
        $this->assertSame('Front', $d->title);
        $this->assertSame('nid.png', $d->original_name);
        $this->assertSame('image/png', $d->mime);
        Storage::disk('local')->assertExists($d->path);
        $this->assertStringStartsWith("tenant-docs/{$t->id}/", $d->path);
    }

    public function test_only_photos_and_pdfs_up_to_the_size_limit_are_taken(): void
    {
        $t = $this->lease()->tenant;

        $this->staffUpload($this->manager, $t, UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload'))->assertSessionHasErrors('file');
        $this->staffUpload($this->manager, $t, $this->realFile('fake.pdf', 'just some words, not a pdf'))->assertSessionHasErrors('file');
        $this->staffUpload($this->manager, $t, UploadedFile::fake()->create('huge.pdf', 9000, 'application/pdf'))->assertSessionHasErrors('file');
        $this->staffUpload($this->manager, $t, null, ['type' => 'passwords'])->assertSessionHasErrors('type');
        $this->assertSame(0, TenantDocument::count());

        $this->staffUpload($this->manager, $t, UploadedFile::fake()->create('agreement.pdf', 300, 'application/pdf'), ['type' => 'agreement'])->assertSessionHasNoErrors();
        $this->assertSame(1, TenantDocument::count());
    }

    public function test_the_file_is_served_with_safe_headers_and_only_to_people_with_the_right(): void
    {
        $t = $this->lease()->tenant;
        $this->staffUpload($this->manager, $t);
        $d = TenantDocument::firstOrFail();
        $url = route('rental.tenants.documents.file', [$t, $d]);

        $res = $this->actingAs($this->caretaker)->get($url)->assertOk();   // may view tenants
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('image/png', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));

        $this->actingAs($this->guard)->get($url)->assertForbidden();
        auth()->logout();
        $this->get($url)->assertRedirect('/login');

        // an id cannot be borrowed through another tenant's address
        $other = $this->lease()->tenant;
        $this->actingAs($this->owner)->get(route('rental.tenants.documents.file', [$other, $d]))->assertNotFound();
    }

    public function test_viewing_is_allowed_but_changing_needs_the_manage_right(): void
    {
        $t = $this->lease()->tenant;
        $this->actingAs($this->caretaker)->get(route('rental.tenants.documents.index', $t))->assertOk()
            ->assertInertia(fn ($p) => $p->where('canManage', false));

        $this->staffUpload($this->caretaker, $t)->assertForbidden();
        $this->staffUpload($this->manager, $t);
        $d = TenantDocument::firstOrFail();
        $this->actingAs($this->caretaker)->delete(route('rental.tenants.documents.destroy', [$t, $d]))->assertForbidden();
        $this->actingAs($this->guard)->get(route('rental.tenants.documents.index', $t))->assertForbidden();
    }

    public function test_staff_can_delete_and_the_file_goes_with_it(): void
    {
        $t = $this->lease()->tenant;
        $this->staffUpload($this->manager, $t);
        $d = TenantDocument::firstOrFail();

        $this->actingAs($this->manager)->delete(route('rental.tenants.documents.destroy', [$t, $d]))->assertSessionHasNoErrors();

        $this->assertSame(0, TenantDocument::count());
        Storage::disk('local')->assertMissing($d->path);
    }

    // ---- tenant -----------------------------------------------------------------------------

    public function test_a_tenant_upload_waits_for_a_check_and_the_right_staff_hear_about_it(): void
    {
        $t = $this->lease()->tenant;
        $this->portalLogin($t);

        $this->portalUpload()->assertSessionHasNoErrors();

        $d = TenantDocument::firstOrFail();
        $this->assertSame('pending', $d->status);
        $this->assertSame('tenant', $d->source);
        $this->assertNull($d->uploaded_by);
        Storage::disk('local')->assertExists($d->path);

        foreach ([$this->manager, $this->owner] as $u) {
            $a = $u->notifications()->get();
            $this->assertCount(1, $a);
            $this->assertSame('tenant_document', $a[0]->data['kind']);
            $this->assertSame($t->name, $a[0]->data['params']['tenant']);
            $this->assertStringContainsString("/tenants/{$t->id}/documents", $a[0]->data['url']);
        }
        $this->assertCount(0, $this->otherManager->notifications);   // another building
        $this->assertCount(0, $this->caretaker->notifications);      // cannot manage tenants
    }

    public function test_staff_accept_or_refuse_and_the_tenant_sees_the_answer(): void
    {
        $lease = $this->lease();
        $t = $lease->tenant;
        $this->portalLogin($t);
        $this->portalUpload();
        $this->portalUpload($this->png('b.png'), ['type' => 'nid']);
        [$a, $b] = [TenantDocument::orderBy('id')->first(), TenantDocument::orderByDesc('id')->first()];

        $this->actingAs($this->manager)->post(route('rental.tenants.documents.verify', [$t, $a]))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('rental.tenants.documents.reject', [$t, $b]), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($this->manager)->post(route('rental.tenants.documents.reject', [$t, $b]), ['note' => 'Too dark, please retake'])->assertSessionHasNoErrors();

        $this->assertSame('verified', $a->fresh()->status);
        $this->assertSame($this->manager->id, $a->fresh()->reviewed_by);
        $this->assertSame('rejected', $b->fresh()->status);

        auth()->logout();
        $this->portalLogin($t);
        $this->get('/portal/documents')->assertInertia(fn ($p) => $p
            ->has('documents', 2)
            ->where('documents.0.status', 'rejected')->where('documents.0.review_note', 'Too dark, please retake')->where('documents.0.can_delete', true)
            ->where('documents.1.status', 'verified')->where('documents.1.can_delete', false));
    }

    public function test_a_tenant_sees_and_opens_only_their_own_files(): void
    {
        $mine = $this->lease()->tenant;
        $other = $this->lease()->tenant;
        $this->staffUpload($this->owner, $other);
        $theirs = TenantDocument::firstOrFail();

        $this->portalLogin($mine);
        $this->portalUpload();
        $own = TenantDocument::where('tenant_id', $mine->id)->firstOrFail();

        $this->get('/portal/documents')->assertInertia(fn ($p) => $p->has('documents', 1)->where('documents.0.id', $own->id));
        $this->get(route('portal.documents.file', $own))->assertOk();
        $this->get(route('portal.documents.file', $theirs))->assertNotFound();
        $this->delete(route('portal.documents.destroy', $theirs))->assertNotFound();
        $this->assertSame(2, TenantDocument::count());
    }

    public function test_a_tenant_can_delete_what_is_waiting_but_not_what_staff_accepted(): void
    {
        $t = $this->lease()->tenant;
        $this->portalLogin($t);
        $this->portalUpload();
        $d = TenantDocument::firstOrFail();

        $this->delete(route('portal.documents.destroy', $d))->assertSessionHasNoErrors();
        $this->assertSame(0, TenantDocument::count());
        Storage::disk('local')->assertMissing($d->path);

        $kept = app(\Modules\Rental\Services\TenantDocumentService::class)->store($t, $this->png('staff.png'), 'nid', null, $this->owner);
        $this->portalLogin($t);
        $this->delete(route('portal.documents.destroy', $kept))->assertForbidden();
        $this->assertSame(1, TenantDocument::count());
    }

    public function test_the_portal_needs_a_login_and_takes_only_safe_files(): void
    {
        $t = $this->lease()->tenant;

        $this->post('/portal/documents', ['type' => 'photo', 'file' => $this->png()])->assertRedirect('/portal/login');
        $this->assertSame(0, TenantDocument::count());

        $this->portalLogin($t);
        $this->portalUpload(UploadedFile::fake()->create('run.php', 5, 'text/x-php'))->assertSessionHasErrors('file');
        $this->portalUpload(UploadedFile::fake()->create('big.pdf', 9000, 'application/pdf'))->assertSessionHasErrors('file');
        $this->portalUpload(null, ['type' => 'nonsense'])->assertSessionHasErrors('type');
        $this->assertSame(0, TenantDocument::count());
    }

    public function test_a_tenant_cannot_flood_the_queue(): void
    {
        $t = $this->lease()->tenant;
        $this->portalLogin($t);

        foreach (range(1, 10) as $i) {
            $this->portalUpload($this->png("p$i.png"))->assertSessionHasNoErrors();
        }
        $this->portalUpload($this->png('p11.png'))->assertSessionHasErrors('file');

        $this->assertSame(10, TenantDocument::count());
    }

    // ---- lists and receipts -----------------------------------------------------------------

    public function test_the_tenant_list_shows_how_many_files_wait(): void
    {
        $t = $this->lease()->tenant;
        $this->lease();
        $this->portalLogin($t);
        $this->portalUpload();
        $this->portalUpload($this->png('b.png'));
        auth('web')->logout();

        $rows = $this->actingAs($this->owner)->get(route('rental.tenants.index'))->viewData('page')['props']['tenants']['data'];

        $this->assertSame([0, 2], collect($rows)->pluck('pending_docs')->sort()->values()->all());
    }

    public function test_a_tenant_can_open_the_receipt_of_their_own_payment_only(): void
    {
        $mine = $this->lease();
        $other = $this->lease();
        $svc = app(BillingService::class);
        foreach ([$mine, $other] as $l) {
            $svc->issue($svc->generateForLease($l, today()->subMonth()->format('Y-m'), $this->owner));
        }
        $pay = fn (Lease $l) => app(PaymentService::class)->receive($l->tenant, $this->b1->id, ['amount' => 4000, 'date' => today()->toDateString(), 'method' => 'cash'], $this->owner);
        $p1 = $pay($mine);
        $p2 = $pay($other);

        $this->portalLogin($mine->tenant);

        $this->get(route('portal.payments.show', $p1))->assertOk()
            ->assertInertia(fn ($p) => $p->where('payment.receipt_no', $p1->receipt_no)->where('payment.amount', 4000)->has('payment.allocations', 1));
        $this->get(route('portal.payments.show', $p2))->assertNotFound();
    }
}
