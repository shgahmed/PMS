<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\TaskInstance;
use Modules\Rental\Models\TaskTemplate;
use Modules\Rental\Services\TaskService;
use Tests\TestCase;

class ChecklistTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $caretaker;

    private User $guard;

    private User $manager;

    private Building $b1;

    private Building $b2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');

        $this->caretaker = $this->staff('caretaker', [$this->b1]);
        $this->guard = $this->staff('guard', [$this->b1]);
        $this->manager = $this->staff('building_manager', [$this->b1]);
    }

    private function building(string $code, array $extra = []): Building
    {
        return Building::create($extra + [
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function staff(string $role, array $buildings): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach(collect($buildings)->pluck('id'));

        return $u;
    }

    private function template(array $override = []): TaskTemplate
    {
        return TaskTemplate::create($override + [
            'title' => 'Lift working', 'role' => 'caretaker', 'frequency' => 'daily', 'end_time' => '10:00', 'input_type' => 'check',
        ]);
    }

    private function service(): TaskService
    {
        return app(TaskService::class);
    }

    /** A pending task for today in B1. */
    private function task(array $templateOverride = []): TaskInstance
    {
        $this->template($templateOverride);
        $this->service()->generateForDate(today());

        return TaskInstance::where('building_id', $this->b1->id)->latest('id')->firstOrFail();
    }

    public function test_frequency_rules(): void
    {
        $daily = new TaskTemplate(['frequency' => 'daily']);
        $weekly = new TaskTemplate(['frequency' => 'weekly', 'frequency_meta' => ['weekday' => 5]]);   // Friday
        $monthly = new TaskTemplate(['frequency' => 'monthly', 'frequency_meta' => ['day_of_month' => 31]]);

        $this->assertTrue($daily->appliesOn(Carbon::parse('2026-12-14')));
        $this->assertTrue($weekly->appliesOn(Carbon::parse('2026-12-18')));    // a Friday
        $this->assertFalse($weekly->appliesOn(Carbon::parse('2026-12-17')));
        $this->assertTrue($monthly->appliesOn(Carbon::parse('2026-12-31')));
        $this->assertFalse($monthly->appliesOn(Carbon::parse('2026-12-30')));
        $this->assertTrue($monthly->appliesOn(Carbon::parse('2027-02-28')));   // short month -> last day
    }

    public function test_generation_is_per_building_idempotent_and_snapshots_the_template(): void
    {
        $this->building('Old', ['lifecycle_status' => 'archived']);
        $all = $this->template(['title' => 'Everywhere', 'photo_required' => true, 'priority' => 'high']);
        $this->template(['title' => 'Only B2', 'building_id' => $this->b2->id]);
        $this->template(['title' => 'Switched off', 'is_active' => false]);

        $this->assertSame(3, $this->service()->generateForDate(today()));   // 2 buildings for "Everywhere" + 1
        $this->assertSame(0, $this->service()->generateForDate(today()));

        $this->assertSame(2, TaskInstance::where('title', 'Everywhere')->count());
        $this->assertSame([$this->b2->id], TaskInstance::where('title', 'Only B2')->pluck('building_id')->all());

        $task = TaskInstance::where('title', 'Everywhere')->firstOrFail();
        $this->assertTrue($task->photo_required);
        $this->assertSame('high', $task->priority);
        $this->assertSame(today()->toDateString().' 10:00:00', $task->due_at->toDateTimeString());

        // editing the template afterwards does not touch the task that already exists
        $all->update(['title' => 'Renamed']);
        $this->assertSame('Everywhere', $task->fresh()->title);
    }

    public function test_command_generates_a_range_of_days(): void
    {
        $this->template();

        $this->artisan('tasks:generate', ['--days' => 3])->assertSuccessful();

        $this->assertSame(6, TaskInstance::count());    // 3 days x 2 buildings
    }

    public function test_completion_rules_per_input_type(): void
    {
        Storage::fake('local');
        $by = $this->caretaker;

        $photo = $this->task(['title' => 'Needs photo', 'photo_required' => true]);
        $this->service()->complete($photo, [], $by);
        $this->assertSame('done', $photo->fresh()->status);
        $this->assertNull($photo->fresh()->photo_path);

        $withPhoto = $this->task(['title' => 'Optional photo', 'photo_required' => true]);
        $this->service()->complete($withPhoto, [], $by, UploadedFile::fake()->image('a.jpg'));
        Storage::disk('local')->assertExists($withPhoto->fresh()->photo_path);

        $number = $this->task(['title' => 'Fuel', 'input_type' => 'number']);
        $this->service()->complete($number, [], $by);
        $this->assertSame('done', $number->fresh()->status);
        $this->assertNull($number->fresh()->value_number);

        $passFail = $this->task(['title' => 'Pump', 'input_type' => 'pass_fail']);
        $this->assertValidationFails(fn () => $this->service()->complete($passFail, [], $by), 'pass_fail');
        $this->service()->complete($passFail, ['pass_fail' => false, 'remark' => 'noisy'], $by);
        $this->assertFalse($passFail->fresh()->pass_fail);

        $check = $this->task(['title' => 'Lights', 'input_type' => 'check']);
        $this->service()->complete($check, ['pass_fail' => false, 'remark' => 'bulb out'], $by);
        $this->assertFalse($check->fresh()->pass_fail);
        $this->assertSame('bulb out', $check->fresh()->remark);

        $text = $this->task(['title' => 'Notes', 'input_type' => 'text']);
        $this->assertValidationFails(fn () => $this->service()->complete($text, ['value_text' => '  '], $by), 'value_text');
    }

    private function assertValidationFails(callable $fn, string $field): void
    {
        try {
            $fn();
            $this->fail("Expected validation error on $field");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public function test_status_flow_skip_verify_send_back(): void
    {
        $task = $this->task();

        $this->assertValidationFails(fn () => $this->service()->verify($task, 5, $this->manager), 'status');   // not done yet

        $this->service()->complete($task, [], $this->caretaker);
        $this->assertValidationFails(fn () => $this->service()->complete($task, [], $this->caretaker), 'status');   // only once
        $this->assertValidationFails(fn () => $this->service()->skip($task, 'x', $this->caretaker), 'status');

        $this->service()->sendBack($task, 'Please redo, lift 2 is stuck');
        $task->refresh();
        $this->assertSame('pending', $task->status);
        $this->assertSame('Please redo, lift 2 is stuck', $task->review_note);

        $this->service()->complete($task, [], $this->caretaker);
        $this->assertNull($task->fresh()->review_note);
        $this->service()->verify($task, 4, $this->manager);
        $this->assertSame('verified', $task->fresh()->status);
        $this->assertSame(4, $task->fresh()->score);

        $other = $this->task(['title' => 'Other']);
        $this->service()->skip($other, 'Lift under repair', $this->caretaker);
        $this->assertSame('skipped', $other->fresh()->status);
    }

    public function test_completion_percent_ignores_skipped(): void
    {
        $this->assertNull(TaskService::percent([]));
        $this->assertSame(50, TaskService::percent([['status' => 'done'], ['status' => 'pending'], ['status' => 'skipped']]));
        $this->assertSame(100, TaskService::percent([['status' => 'verified'], ['status' => 'skipped']]));
        $this->assertNull(TaskService::percent([['status' => 'skipped']]));
    }

    public function test_overdue_is_derived_from_the_deadline(): void
    {
        $task = $this->task();
        $task->update(['due_at' => now()->subHour()]);
        $this->assertTrue($task->fresh()->isOverdue());

        $this->service()->complete($task, [], $this->caretaker);
        $this->assertFalse($task->fresh()->isOverdue());
    }

    public function test_today_page_creates_tasks_and_shows_each_role_only_its_own(): void
    {
        $this->template(['title' => 'Lift working', 'role' => 'caretaker']);
        $this->template(['title' => 'Night round', 'role' => 'guard']);
        $this->template(['title' => 'Everyone', 'role' => 'any']);

        $page = $this->actingAs($this->caretaker)->get('/rental/checklist')->assertOk()->viewData('page')['props'];
        $titles = collect($page['groups'])->flatMap(fn ($g) => collect($g['tasks'])->pluck('title'))->all();
        $this->assertEqualsCanonicalizing(['Lift working', 'Everyone'], $titles);

        $page = $this->actingAs($this->manager)->get('/rental/checklist')->viewData('page')['props'];
        $this->assertSame(3, $page['summary']['total']);

        // only the buildings the user can see get their tasks created on demand - B2 is nobody's here
        $this->assertSame(3, TaskInstance::count());
        $this->assertSame(0, TaskInstance::where('building_id', $this->b2->id)->count());
    }

    public function test_http_complete_verify_and_permissions(): void
    {
        Storage::fake('local');
        $task = $this->task(['photo_required' => true]);
        $guardTask = $this->task(['title' => 'Night round', 'role' => 'guard']);

        // a guard cannot touch the caretaker's task, a caretaker cannot verify
        $this->actingAs($this->guard)->post("/rental/checklist/tasks/{$task->id}/complete")->assertForbidden();
        $this->actingAs($this->caretaker)->post("/rental/checklist/tasks/{$guardTask->id}/complete")->assertForbidden();

        // a photo may be attached, but the daily check does not require one
        $this->actingAs($this->caretaker)->post("/rental/checklist/tasks/{$task->id}/complete", ['photo' => UploadedFile::fake()->image('p.jpg')])->assertSessionHasNoErrors();
        $this->assertSame('done', $task->fresh()->status);
        Storage::disk('local')->assertExists($task->fresh()->photo_path);

        $this->actingAs($this->caretaker)->post("/rental/checklist/tasks/{$task->id}/verify")->assertForbidden();
        $this->actingAs($this->manager)->post("/rental/checklist/tasks/{$task->id}/verify", ['score' => 9])->assertSessionHasErrors('score');
        $this->actingAs($this->manager)->post("/rental/checklist/tasks/{$task->id}/verify", ['score' => 5])->assertSessionHasNoErrors();
        $this->assertSame('verified', $task->fresh()->status);

        $open = $this->task(['title' => 'Manual save']);
        $this->actingAs($this->caretaker)->post('/rental/checklist/save', [
            'items' => [['id' => $open->id, 'pass_fail' => false, 'remark' => 'Lamp out']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('done', $open->fresh()->status);
        $this->assertFalse($open->fresh()->pass_fail);

        $this->actingAs($this->caretaker)->post('/rental/checklist/update', [
            'items' => [['id' => $open->id, 'pass_fail' => false, 'remark' => 'Changed note', 'action_note' => 'Electrician called']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('Lamp out', $open->fresh()->remark);
        $this->assertSame('Electrician called', $open->fresh()->action_note);

        // photo is private to people who may see the task
        $this->actingAs($this->manager)->get("/rental/checklist/tasks/{$task->id}/photo")->assertOk();
        $this->actingAs($this->guard)->get("/rental/checklist/tasks/{$task->id}/photo")->assertForbidden();
        $stranger = $this->staff('caretaker', [$this->b2]);
        $this->actingAs($stranger)->get("/rental/checklist/tasks/{$task->id}/photo")->assertForbidden();
    }

    public function test_cannot_complete_a_task_of_a_future_day(): void
    {
        $this->template();
        $this->service()->generateForDate(today()->addDay());
        $future = TaskInstance::whereDate('date', today()->addDay()->toDateString())->where('building_id', $this->b1->id)->firstOrFail();

        $this->actingAs($this->caretaker)->post("/rental/checklist/tasks/{$future->id}/complete")->assertSessionHasErrors('status');
        $this->actingAs($this->caretaker)->get('/rental/checklist?date='.today()->addDay()->toDateString())->assertSessionHasErrors('date');
    }

    public function test_board_and_templates_are_for_the_right_people(): void
    {
        $this->template();
        $this->service()->generateForDate(today());

        $this->actingAs($this->manager)->get('/rental/checklist/board')->assertOk();
        $this->actingAs($this->caretaker)->get('/rental/checklist/board')->assertForbidden();
        $this->actingAs($this->caretaker)->get('/rental/checklist/templates')->assertForbidden();
        $this->actingAs($this->manager)->get('/rental/checklist/templates')->assertOk();

        $board = $this->actingAs($this->manager)->get('/rental/checklist/board?days=7')->viewData('page')['props'];
        $this->assertCount(7, $board['dates']);
        $this->assertSame([0], collect($board['rows'])->pluck('average')->unique()->values()->all());   // nothing done yet
    }

    public function test_template_management_is_limited_to_own_buildings(): void
    {
        $payload = ['title' => 'Check meters', 'frequency' => 'weekly', 'weekday' => 2, 'role' => 'caretaker', 'photo_required' => false,
            'input_type' => 'check', 'priority' => 'normal', 'is_active' => true, 'end_time' => '17:30'];

        // the manager may add one for his own building ...
        $this->actingAs($this->manager)->post('/rental/checklist/templates', $payload + ['building_id' => $this->b1->id])->assertSessionHasNoErrors();
        $t = TaskTemplate::firstOrFail();
        $this->assertSame(['weekday' => 2], $t->frequency_meta);

        // ... not for another building, and not "all buildings"
        $this->actingAs($this->manager)->post('/rental/checklist/templates', $payload + ['building_id' => $this->b2->id])->assertForbidden();
        $this->actingAs($this->manager)->post('/rental/checklist/templates', $payload)->assertSessionHasErrors('building_id');

        // weekly needs the weekday
        $this->actingAs($this->owner)->post('/rental/checklist/templates', ['weekday' => null] + $payload)->assertSessionHasErrors('weekday');
        $this->actingAs($this->owner)->post('/rental/checklist/templates', $payload)->assertSessionHasNoErrors();

        // the all-buildings template belongs to owner / GM
        $global = TaskTemplate::whereNull('building_id')->firstOrFail();
        $this->actingAs($this->manager)->get("/rental/checklist/templates/{$global->id}/edit")->assertForbidden();
        $this->actingAs($this->owner)->get("/rental/checklist/templates/{$global->id}/edit")->assertOk();
        $this->actingAs($this->owner)->delete("/rental/checklist/templates/{$global->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted($global);
    }

    public function test_starter_templates_are_seeded_only_once(): void
    {
        $this->seed(RentalDatabaseSeeder::class);
        $count = TaskTemplate::count();
        $this->assertGreaterThan(5, $count);

        TaskTemplate::first()->delete();
        $this->seed(RentalDatabaseSeeder::class);
        $this->assertSame($count - 1, TaskTemplate::count());   // not re-created after somebody removed one
    }
}
