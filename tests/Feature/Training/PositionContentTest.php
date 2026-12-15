<?php

namespace Tests\Feature\Training;

use App\Enums\Position;
use App\Models\Category;
use App\Models\ChecklistItem;
use App\Models\Evaluation;
use App\Models\Quiz;
use App\Models\Section;
use App\Models\Store;
use App\Models\Trainee;
use App\Models\User;
use App\Services\Training\ReportAnalytics;
use App\Services\Training\TraineeProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Each position (Crew Member, Crew Leader, Assistant Manager) has its own
 * Content Builder, and a trainee only ever sees and is measured against the
 * content of the position chosen when they were added.
 */
class PositionContentTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $manager;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::factory()->create();
        $this->manager = User::factory()->manager($this->store)->create();
        $this->admin = User::factory()->superAdmin()->create();
    }

    /**
     * A published station with one category holding $items countable items.
     *
     * @return array{section: Section, category: Category, items: list<ChecklistItem>}
     */
    private function content(Position $position, int $items, string $title = 'Station'): array
    {
        $section = Section::factory()->forPosition($position)->published()->create(['title' => $title]);
        $category = Category::factory()->create(['section_id' => $section->id]);

        return [
            'section' => $section,
            'category' => $category,
            'items' => array_map(
                fn (int $order): ChecklistItem => ChecklistItem::factory()->withoutRating()->create([
                    'category_id' => $category->id,
                    'order' => $order,
                ]),
                range(0, $items - 1),
            ),
        ];
    }

    private function trainee(Position|string|null $position): Trainee
    {
        return Trainee::factory()->forStore($this->store)->create([
            'position' => $position instanceof Position ? $position->value : $position,
        ]);
    }

    private function complete(Trainee $trainee, ChecklistItem $item): void
    {
        Evaluation::factory()->create([
            'trainee_id' => $trainee->id,
            'checklist_item_id' => $item->id,
            'completed' => true,
            'completed_at' => now(),
        ]);
    }

    // --- Content Builder ---------------------------------------------------

    public function test_sections_default_to_crew_member_content(): void
    {
        $section = Section::factory()->create();

        $this->assertSame(Position::CrewMember, $section->refresh()->position);
    }

    public function test_each_position_has_its_own_builder(): void
    {
        $this->withoutVite();
        $this->content(Position::CrewMember, 1, 'Front Counter CM');
        $this->content(Position::CrewLeader, 1, 'Front Counter CL');
        $this->content(Position::CrewLeader, 1, 'Shift Leading');
        $this->content(Position::AssistantManager, 1, 'Scheduling');

        $this->actingAs($this->admin)
            ->get(route('training.sections.index', ['position' => 'Crew Leader']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('training/builder/index')
                ->where('position', ['value' => 'Crew Leader', 'label' => 'Content – Crew Leader', 'code' => 'CL'])
                ->has('sections', 2)
                ->where('statusCounts.all', 2)
                ->has('positionOptions', 3)
            );

        $this->actingAs($this->admin)
            ->get(route('training.sections.index', ['position' => 'Assistant Manager']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('sections', 1)
                ->where('sections.0.title', 'Scheduling')
            );
    }

    public function test_the_builder_opens_on_crew_member_content_by_default(): void
    {
        $this->withoutVite();
        $this->content(Position::CrewMember, 1, 'Crew station');
        $this->content(Position::CrewLeader, 1, 'Leader station');

        $this->actingAs($this->admin)
            ->get(route('training.sections.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('position.value', 'Crew Member')
                ->has('sections', 1)
                ->where('sections.0.title', 'Crew station')
            );

        $this->actingAs($this->admin)
            ->get(route('training.sections.index', ['position' => 'Cook']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('position.value', 'Crew Member'));
    }

    public function test_a_new_station_is_created_in_the_chosen_position(): void
    {
        $this->actingAs($this->admin)
            ->post(route('training.sections.store'), ['title' => 'Closing', 'position' => 'Assistant Manager'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('training.sections.index', ['position' => 'Assistant Manager']));

        $this->assertSame(Position::AssistantManager, Section::firstWhere('title', 'Closing')->position);
    }

    public function test_a_new_station_needs_a_valid_position(): void
    {
        $this->actingAs($this->admin)
            ->post(route('training.sections.store'), ['title' => 'No position'])
            ->assertSessionHasErrors('position');

        $this->actingAs($this->admin)
            ->post(route('training.sections.store'), ['title' => 'Bad position', 'position' => 'Cook'])
            ->assertSessionHasErrors('position');

        $this->assertSame(0, Section::count());
    }

    public function test_editing_a_station_never_changes_its_position(): void
    {
        $section = Section::factory()->forPosition(Position::CrewLeader)->create();

        $this->actingAs($this->admin)
            ->put(route('training.sections.update', $section), ['title' => 'Renamed', 'position' => 'Assistant Manager'])
            ->assertSessionHasNoErrors();

        $section->refresh();
        $this->assertSame('Renamed', $section->title);
        $this->assertSame(Position::CrewLeader, $section->position);
    }

    public function test_the_section_page_only_offers_move_targets_in_its_own_position(): void
    {
        $this->withoutVite();
        $leader = $this->content(Position::CrewLeader, 1, 'Leader A');
        $this->content(Position::CrewLeader, 1, 'Leader B');
        $this->content(Position::CrewMember, 1, 'Crew A');

        $this->actingAs($this->admin)
            ->get(route('training.sections.edit', $leader['section']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('position.code', 'CL')
                ->has('moveTargets', 2)
            );
    }

    public function test_store_managers_cannot_open_any_content_builder(): void
    {
        $section = Section::factory()->forPosition(Position::CrewLeader)->create();

        foreach (['Crew Member', 'Crew Leader', 'Assistant Manager'] as $position) {
            $this->actingAs($this->manager)
                ->get(route('training.sections.index', ['position' => $position]))
                ->assertForbidden();
        }

        $this->actingAs($this->manager)->get(route('training.sections.edit', $section))->assertForbidden();
        $this->actingAs($this->manager)
            ->post(route('training.sections.store'), ['title' => 'X', 'position' => 'Crew Leader'])
            ->assertForbidden();
        $this->actingAs($this->manager)
            ->put(route('training.sections.update', $section), ['title' => 'X'])
            ->assertForbidden();
    }

    public function test_content_cannot_be_moved_into_another_positions_content(): void
    {
        $crew = $this->content(Position::CrewMember, 1);
        $leader = $this->content(Position::CrewLeader, 1);

        $this->actingAs($this->admin)
            ->post(route('training.categories.move'), [
                'ids' => [$crew['category']->id],
                'section_id' => $leader['section']->id,
            ])
            ->assertSessionHasErrors('section_id');
        $this->assertSame($crew['section']->id, $crew['category']->refresh()->section_id);

        $this->actingAs($this->admin)
            ->post(route('training.items.move'), [
                'ids' => [$crew['items'][0]->id],
                'category_id' => $leader['category']->id,
            ])
            ->assertSessionHasErrors('category_id');
        $this->assertSame($crew['category']->id, $crew['items'][0]->refresh()->category_id);
    }

    public function test_content_can_still_be_moved_within_a_position(): void
    {
        $first = $this->content(Position::CrewLeader, 1, 'First');
        $second = $this->content(Position::CrewLeader, 1, 'Second');

        $this->actingAs($this->admin)
            ->post(route('training.items.move'), [
                'ids' => [$first['items'][0]->id],
                'category_id' => $second['category']->id,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame($second['category']->id, $first['items'][0]->refresh()->category_id);
    }

    // --- What a trainee sees -----------------------------------------------

    public function test_a_trainee_only_sees_their_own_positions_content(): void
    {
        $this->content(Position::CrewMember, 2, 'Crew station');
        $this->content(Position::CrewLeader, 3, 'Leader station');
        $this->content(Position::AssistantManager, 1, 'Manager station');

        $progress = app(TraineeProgress::class);

        $leader = $progress->detail($this->trainee(Position::CrewLeader));
        $this->assertSame(['Leader station'], array_column($leader['sections'], 'title'));
        $this->assertSame(3, $leader['stats']['total']);

        $assistant = $progress->detail($this->trainee(Position::AssistantManager));
        $this->assertSame(['Manager station'], array_column($assistant['sections'], 'title'));
        $this->assertSame(1, $assistant['stats']['total']);
    }

    public function test_a_position_without_content_yet_shows_nothing(): void
    {
        $this->content(Position::CrewMember, 2);

        $detail = app(TraineeProgress::class)->detail($this->trainee(Position::AssistantManager));

        $this->assertSame([], $detail['sections']);
        $this->assertSame(0, $detail['stats']['total']);
    }

    public function test_content_added_after_the_trainee_was_assigned_shows_once_published(): void
    {
        $this->content(Position::AssistantManager, 1, 'Existing station');
        $trainee = $this->trainee(Position::AssistantManager);
        $progress = app(TraineeProgress::class);

        // A station added later starts as a draft, so trainees don't see it yet.
        $later = Section::factory()->forPosition(Position::AssistantManager)->draft()->create(['title' => 'Added later']);
        $category = Category::factory()->create(['section_id' => $later->id]);
        ChecklistItem::factory()->withoutRating()->create(['category_id' => $category->id]);

        $this->assertSame(['Existing station'], array_column($progress->detail($trainee)['sections'], 'title'));

        // Publishing it puts it on the trainee's page, counted in their total.
        $this->actingAs($this->admin)->patch(route('training.sections.publish', $later))->assertSessionHasNoErrors();

        $detail = app(TraineeProgress::class)->detail($trainee);
        $this->assertSame(['Existing station', 'Added later'], array_column($detail['sections'], 'title'));
        $this->assertSame(2, $detail['stats']['total']);

        // Items added to an already-published station show straight away.
        ChecklistItem::factory()->withoutRating()->create(['category_id' => $category->id]);

        $this->assertSame(3, app(TraineeProgress::class)->detail($trainee)['stats']['total']);
    }

    public function test_an_older_or_missing_position_follows_crew_member_content(): void
    {
        $this->content(Position::CrewMember, 2, 'Crew station');
        $this->content(Position::CrewLeader, 3, 'Leader station');

        foreach (['Cashier', null] as $legacy) {
            $detail = app(TraineeProgress::class)->detail($this->trainee($legacy));

            $this->assertSame(['Crew station'], array_column($detail['sections'], 'title'));
        }
    }

    public function test_the_trainee_page_shows_the_content_for_the_position_picked_at_assignment(): void
    {
        $this->withoutVite();
        $this->content(Position::CrewMember, 1, 'Crew station');
        $this->content(Position::CrewLeader, 1, 'Leader station');

        $this->actingAs($this->manager)
            ->post(route('trainees.store'), [
                'name' => 'New Leader',
                'position' => 'Crew Leader',
                'hired_at' => '2026-12-01',
            ])
            ->assertSessionHasNoErrors();

        $trainee = Trainee::firstWhere('name', 'New Leader');

        $this->actingAs($this->manager)
            ->get(route('trainees.show', $trainee))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('progress.sections', 1)
                ->where('progress.sections.0.title', 'Leader station')
            );
    }

    public function test_roster_stats_measure_each_trainee_against_their_own_curriculum(): void
    {
        $crew = $this->content(Position::CrewMember, 2);
        $leader = $this->content(Position::CrewLeader, 3);
        $crewTrainee = $this->trainee(Position::CrewMember);
        $leaderTrainee = $this->trainee(Position::CrewLeader);

        $this->complete($crewTrainee, $crew['items'][0]);
        $this->complete($leaderTrainee, $leader['items'][0]);
        $this->complete($leaderTrainee, $leader['items'][1]);

        $stats = app(TraineeProgress::class)->rosterStats([$crewTrainee->id, $leaderTrainee->id]);

        $this->assertSame(['completed' => 1, 'total' => 2], [
            'completed' => $stats[$crewTrainee->id]['completed'],
            'total' => $stats[$crewTrainee->id]['total'],
        ]);
        $this->assertSame(['completed' => 2, 'total' => 3], [
            'completed' => $stats[$leaderTrainee->id]['completed'],
            'total' => $stats[$leaderTrainee->id]['total'],
        ]);
    }

    public function test_the_manager_dashboard_completion_uses_each_trainees_own_total(): void
    {
        $this->withoutVite();
        $crew = $this->content(Position::CrewMember, 2);
        $this->content(Position::CrewLeader, 3);
        $crewTrainee = $this->trainee(Position::CrewMember);
        $this->trainee(Position::CrewLeader);

        $this->complete($crewTrainee, $crew['items'][0]);
        $this->complete($crewTrainee, $crew['items'][1]);

        // 2 of the 5 items between them (2 for the crew member, 3 for the leader).
        $this->actingAs($this->manager)
            ->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('managerStats.completion', 40));
    }

    // --- Guards on other positions' content ---------------------------------

    public function test_a_trainee_cannot_be_evaluated_on_another_positions_item(): void
    {
        $crew = $this->content(Position::CrewMember, 1);
        $leader = $this->content(Position::CrewLeader, 1);
        $trainee = $this->trainee(Position::CrewMember);

        $this->actingAs($this->manager)
            ->put(route('trainees.evaluations.update', [$trainee, $leader['items'][0]]), ['completed' => true])
            ->assertNotFound();
        $this->assertSame(0, Evaluation::count());

        $this->actingAs($this->manager)
            ->put(route('trainees.evaluations.update', [$trainee, $crew['items'][0]]), ['completed' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Evaluation::count());
    }

    public function test_a_quiz_can_only_be_sent_for_the_trainees_own_position(): void
    {
        $crewQuiz = Quiz::factory()->withQuestions(3)->create([
            'section_id' => $this->content(Position::CrewMember, 1)['section']->id,
        ]);
        $leaderQuiz = Quiz::factory()->withQuestions(3)->create([
            'section_id' => $this->content(Position::CrewLeader, 1)['section']->id,
        ]);
        $trainee = $this->trainee(Position::CrewMember);

        $this->actingAs($this->admin)
            ->post(route('trainees.quiz-attempts.store', $trainee), ['quiz_id' => $leaderQuiz->id])
            ->assertSessionHasErrors('quiz_id');
        $this->assertSame(0, $trainee->quizAttempts()->count());

        $this->actingAs($this->admin)
            ->post(route('trainees.quiz-attempts.store', $trainee), ['quiz_id' => $crewQuiz->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $trainee->quizAttempts()->count());
    }

    public function test_a_development_plan_only_takes_items_from_the_trainees_position(): void
    {
        $crew = $this->content(Position::CrewMember, 1);
        $leader = $this->content(Position::CrewLeader, 1);
        $trainee = $this->trainee(Position::CrewLeader);

        $this->actingAs($this->admin)
            ->put(route('trainees.development.update', $trainee), [
                'item_ids' => [$crew['items'][0]->id, $leader['items'][0]->id],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame([$leader['items'][0]->id], $trainee->developmentItems()->pluck('checklist_items.id')->all());
    }

    public function test_the_development_plan_picker_lists_the_trainees_position_only(): void
    {
        $this->content(Position::CrewMember, 1, 'Crew station');
        $this->content(Position::CrewLeader, 1, 'Leader station');
        $progress = app(TraineeProgress::class);

        $this->assertSame(['Leader station'], array_column($progress->pickerTree(Position::CrewLeader), 'title'));
        $this->assertSame(['Crew station'], array_column($progress->pickerTree(Position::CrewMember), 'title'));
    }

    // --- Position is chosen once --------------------------------------------

    public function test_a_store_manager_cannot_change_a_trainees_position(): void
    {
        $trainee = $this->trainee(Position::CrewMember);

        $this->actingAs($this->manager)
            ->put(route('trainees.update', $trainee), ['name' => 'Renamed', 'position' => 'Crew Leader'])
            ->assertSessionHasErrors('position');

        $trainee->refresh();
        $this->assertSame('Crew Member', $trainee->position);
        $this->assertSame($trainee->getOriginal('name'), $trainee->name);
    }

    public function test_a_store_manager_can_still_edit_other_details_and_resubmit_the_same_position(): void
    {
        $trainee = $this->trainee(Position::CrewLeader);

        $this->actingAs($this->manager)
            ->put(route('trainees.update', $trainee), ['name' => 'Renamed', 'position' => 'Crew Leader'])
            ->assertSessionHasNoErrors();

        // Leaving it out (as the edit page does once locked) is fine too.
        $this->actingAs($this->manager)
            ->put(route('trainees.update', $trainee), ['name' => 'Renamed again'])
            ->assertSessionHasNoErrors();

        $trainee->refresh();
        $this->assertSame('Renamed again', $trainee->name);
        $this->assertSame('Crew Leader', $trainee->position);
    }

    public function test_the_edit_page_reports_whether_the_position_is_locked(): void
    {
        $this->withoutVite();
        $assigned = $this->trainee(Position::CrewMember);
        $legacy = $this->trainee('Cashier');

        $this->actingAs($this->manager)
            ->get(route('trainees.edit', $assigned))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('positionLocked', true));

        $this->actingAs($this->manager)
            ->get(route('trainees.edit', $legacy))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('positionLocked', false));

        $this->actingAs($this->admin)
            ->get(route('trainees.edit', $assigned))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('positionLocked', false));
    }

    public function test_a_trainee_without_a_real_position_can_be_given_one_once(): void
    {
        $trainee = $this->trainee('Cashier');

        $this->actingAs($this->manager)
            ->put(route('trainees.update', $trainee), ['name' => $trainee->name, 'position' => 'Crew Leader'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Crew Leader', $trainee->refresh()->position);

        $this->actingAs($this->manager)
            ->put(route('trainees.update', $trainee), ['name' => $trainee->name, 'position' => 'Assistant Manager'])
            ->assertSessionHasErrors('position');
        $this->assertSame('Crew Leader', $trainee->refresh()->position);
    }

    public function test_a_super_admin_can_correct_a_trainees_position(): void
    {
        $trainee = $this->trainee(Position::CrewMember);

        $this->actingAs($this->admin)
            ->put(route('trainees.update', $trainee), ['name' => $trainee->name, 'position' => 'Assistant Manager'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Assistant Manager', $trainee->refresh()->position);
    }

    // --- Reports -------------------------------------------------------------

    public function test_report_completion_is_measured_against_each_trainees_own_curriculum(): void
    {
        $crew = $this->content(Position::CrewMember, 2);
        $this->content(Position::CrewLeader, 3);
        $crewTrainee = $this->trainee(Position::CrewMember);
        $this->trainee(Position::CrewLeader);

        $this->complete($crewTrainee, $crew['items'][0]);
        $this->complete($crewTrainee, $crew['items'][1]);

        $analytics = app(ReportAnalytics::class);
        $scope = $analytics->for($this->admin);

        $this->assertSame(40, $analytics->overview($scope)['completion']);

        $row = $analytics->storePerformance($scope)[0];
        $this->assertSame(40, $row['completion']);
    }

    public function test_station_reports_measure_a_station_against_trainees_of_its_position(): void
    {
        $crew = $this->content(Position::CrewMember, 2, 'Front Counter');
        $this->content(Position::CrewLeader, 3, 'Front Counter');
        $crewTrainee = $this->trainee(Position::CrewMember);
        $this->trainee(Position::CrewLeader);

        $this->complete($crewTrainee, $crew['items'][0]);
        $this->complete($crewTrainee, $crew['items'][1]);

        $analytics = app(ReportAnalytics::class);
        $insights = $analytics->stationInsights($analytics->for($this->admin));

        // The crew station is done by its one trainee — the leader doesn't dilute it.
        $this->assertSame(
            ['Front Counter · CM' => 100, 'Front Counter · CL' => 0],
            array_column($insights['sections'], 'completion', 'title'),
        );
    }

    public function test_station_titles_stay_plain_while_only_one_position_has_content(): void
    {
        $this->content(Position::CrewMember, 1, 'Front Counter');
        $this->trainee(Position::CrewMember);

        $analytics = app(ReportAnalytics::class);
        $insights = $analytics->stationInsights($analytics->for($this->admin));

        $this->assertSame(['Front Counter'], array_column($insights['sections'], 'title'));
    }

    public function test_importance_completion_is_measured_per_position(): void
    {
        $crew = $this->content(Position::CrewMember, 1);
        $this->content(Position::CrewLeader, 1);
        ChecklistItem::query()->update(['importance' => 'highly_important']);
        $crewTrainee = $this->trainee(Position::CrewMember);
        $this->trainee(Position::CrewLeader);

        $this->complete($crewTrainee, $crew['items'][0]);

        $analytics = app(ReportAnalytics::class);
        $rows = collect($analytics->importanceBreakdown($analytics->for($this->admin)))->keyBy('importance');

        // 1 item completed of 2 possible (one item per trainee's own curriculum).
        $this->assertSame(50, $rows['highly_important']['completion']);
    }
}
