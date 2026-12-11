<?php

namespace Tests\Unit;

use App\Support\PageNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PageNumberTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function queryValues(): array
    {
        return [
            'positive integer' => ['3', 3],
            'surrounding spaces' => [' 4 ', 4],
            'zero' => ['0', 1],
            'negative' => ['-2', 1],
            'decimal' => ['2.5', 1],
            'text' => ['abc', 1],
            'empty' => ['', 1],
            'null' => [null, 1],
            'array' => [['2'], 1],
        ];
    }

    #[Test]
    #[DataProvider('queryValues')]
    public function test_from_query_falls_back_to_the_first_page(mixed $value, int $expected): void
    {
        $this->assertSame($expected, PageNumber::fromQuery($value));
    }

    #[Test]
    public function test_last_page_is_at_least_one(): void
    {
        $this->assertSame(1, PageNumber::lastPage(0, 20));
        $this->assertSame(1, PageNumber::lastPage(20, 20));
        $this->assertSame(2, PageNumber::lastPage(21, 20));
    }

    #[Test]
    public function test_clamp_keeps_an_in_range_page(): void
    {
        $this->assertSame(2, PageNumber::clamp(2, 45, 20));
    }

    #[Test]
    public function test_clamp_lands_an_out_of_range_page_on_the_last_one(): void
    {
        $this->assertSame(3, PageNumber::clamp(9, 45, 20));
        $this->assertSame(1, PageNumber::clamp(5, 0, 20));
        $this->assertSame(1, PageNumber::clamp(0, 45, 20));
    }

    #[Test]
    public function test_meta_describes_the_current_slice(): void
    {
        $this->assertSame([
            'currentPage' => 3,
            'lastPage' => 3,
            'perPage' => 20,
            'total' => 45,
            'from' => 41,
            'to' => 45,
        ], PageNumber::meta(3, 45, 20));
    }

    #[Test]
    public function test_meta_of_an_empty_list_has_no_bounds(): void
    {
        $this->assertSame([
            'currentPage' => 1,
            'lastPage' => 1,
            'perPage' => 20,
            'total' => 0,
            'from' => null,
            'to' => null,
        ], PageNumber::meta(1, 0, 20));
    }
}
