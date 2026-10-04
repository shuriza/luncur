<?php

namespace Tests\Unit;

use App\Support\ActivityActions;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The activity log is only useful if every action it can contain has a label.
 *
 * The labels used to live in two frontend maps that had already drifted apart,
 * so actions like `revision` and `account_plan_changed` reached the UI as raw
 * identifiers. This guard fails when a service writes an action the catalogue
 * does not describe — which is the moment a new action is introduced.
 */
class ActivityActionCatalogueTest extends TestCase
{
    public function test_every_action_written_in_the_application_has_a_label(): void
    {
        $missing = [];

        foreach ($this->actionsWrittenInApp() as $action) {
            if (ActivityActions::label($action) === $action) {
                $missing[] = $action;
            }
        }

        sort($missing);

        $this->assertSame([], $missing, 'These actions have no label in ActivityActions: '.implode(', ', $missing));
    }

    public function test_labels_are_human_readable_and_do_not_leak_identifiers(): void
    {
        foreach (ActivityActions::labels() as $action => $label) {
            $this->assertNotSame($action, $label, "The label for {$action} is still the raw identifier.");
            $this->assertStringNotContainsString('_', $label, "The label for {$action} still looks like an identifier.");
            $this->assertNotSame('', trim($label), "The label for {$action} is empty.");
        }
    }

    public function test_platform_actions_are_separated_from_project_actions(): void
    {
        // An account-level change must not appear in a project's own history.
        $this->assertTrue(ActivityActions::isPlatform(ActivityActions::ACCOUNT_PLAN_CHANGED));
        $this->assertTrue(ActivityActions::isPlatform(ActivityActions::ENTITLEMENT_OVERRIDE_SET));
        $this->assertTrue(ActivityActions::isPlatform(ActivityActions::PLAN_CHANGE_REQUESTED));

        $this->assertFalse(ActivityActions::isPlatform(ActivityActions::PUBLISH));
        $this->assertFalse(ActivityActions::isPlatform(ActivityActions::REVISION));
        $this->assertFalse(ActivityActions::isPlatform(ActivityActions::MEMBER_INVITED));
    }

    public function test_an_unknown_action_falls_back_to_its_identifier_instead_of_going_blank(): void
    {
        $this->assertSame('something_new', ActivityActions::label('something_new'));
    }

    /**
     * Every literal action name the application writes.
     *
     * Both `ActivityEvent::create(['action' => ...])` and the shared `record()`
     * helpers are covered by reading the source, so a new write site is caught
     * wherever it lives.
     *
     * @return list<string>
     */
    private function actionsWrittenInApp(): array
    {
        $actions = [];

        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $contents = File::get($file->getPathname());

            // Only files that actually write to the activity log count. The
            // API controller also writes to the `operations` ledger, whose
            // actions (`deploy`, `publish`) are a different vocabulary and must
            // not be pulled in here.
            if (! str_contains($contents, 'ActivityEvent::create')) {
                continue;
            }

            // ['action' => 'name'] literals, plus the action passed to a shared
            // `record()` helper in the same file.
            if (preg_match_all("/'action'\s*=>\s*'([a-z_]+)'/", $contents, $matches) !== false) {
                $actions = [...$actions, ...$matches[1]];
            }

            if (preg_match_all("/record\([^;]*?'([a-z_]+)'\s*,/s", $contents, $matches) !== false) {
                $actions = [...$actions, ...$matches[1]];
            }
        }

        // `'revision'` is written as a literal in the committer; the two ternary
        // actions in the release service are added explicitly because a regex
        // cannot evaluate the condition.
        $actions = [...$actions, ActivityActions::RESTORE_SNAPSHOT, ActivityActions::RESTORE_FILES];

        return array_values(array_unique(array_filter($actions)));
    }
}
