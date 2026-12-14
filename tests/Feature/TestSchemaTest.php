<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class TestSchemaTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    public function test_schema_migrates_and_helpers_build_a_job(): void
    {
        $job = $this->makeJob(16);
        $this->completeJob($job, now());
        $this->logRemediation($job);
        $this->queueResultRow($job);
        $this->makeTemplate(4, 'nc');
        $inspector = $this->makeInspector();

        $this->assertNotEmpty($job->installer->user->email);
        $this->assertNotNull($inspector->propertyInspector);
    }
}
