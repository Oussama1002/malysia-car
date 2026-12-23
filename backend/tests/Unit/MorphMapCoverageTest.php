<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Tests\TestCase;

/**
 * Relation::enforceMorphMap is on: a model without an alias throws on
 * getMorphClass(). AuditLogger swallows that (the audit row is silently
 * lost) and NotificationService does not (500). Every model needs an alias.
 */
class MorphMapCoverageTest extends TestCase
{
    public function test_every_model_has_a_morph_alias(): void
    {
        $mapped = array_flip(Relation::morphMap());
        $missing = [];

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            if (! class_exists($class)) {
                continue;
            }
            $ref = new \ReflectionClass($class);
            if ($ref->isAbstract() || ! $ref->isSubclassOf(Model::class)) {
                continue;
            }
            if (! isset($mapped[$class])) {
                $missing[] = $class;
            }
        }

        $this->assertSame([], $missing, 'Add these models to the morph map in AppServiceProvider::boot().');
    }
}
