<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ReflectionClass;
use Tests\TestCase;

/**
 * A model without a factory pushes every test to hand-build records, which is
 * how test setup drifts away from the production shape. This guard fails as
 * soon as a new model is added without one.
 *
 * It is a structural gate, not a coverage gate: the project installs neither
 * pcov nor xdebug, so a numeric coverage threshold cannot be enforced in this
 * environment. This invariant can be, and it is the one that actually kept
 * fourteen models unfactored.
 */
class ModelFactoryCoverageTest extends TestCase
{
    public function test_every_application_model_has_a_factory(): void
    {
        $missing = [];

        foreach (File::files(app_path('Models')) as $file) {
            $class = 'App\\Models\\'.Str::before($file->getFilename(), '.php');

            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }

            if (! $this->hasFactory($reflection)) {
                $missing[] = $class;
            }
        }

        $this->assertSame([], $missing, 'These models have no factory: '.implode(', ', $missing));
    }

    /**
     * @param  ReflectionClass<Model>  $reflection
     */
    private function hasFactory(ReflectionClass $reflection): bool
    {
        $class = $reflection->getName();

        return method_exists($class, 'factory')
            && class_exists('Database\\Factories\\'.$reflection->getShortName().'Factory');
    }
}
