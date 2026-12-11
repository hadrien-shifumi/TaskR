<?php

namespace Tests\Unit;

use App\Enums\StatusCategory;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StatusCategoryTest extends TestCase
{
    #[Test]
    public function test_open_values_are_backlog_and_in_progress(): void
    {
        $this->assertSame(['backlog', 'in_progress'], StatusCategory::openValues());
    }

    #[Test]
    public function test_closed_values_are_done_and_cancelled(): void
    {
        $this->assertSame(['done', 'cancelled'], StatusCategory::closedValues());
    }
}
