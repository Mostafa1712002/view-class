<?php

namespace Tests\Unit;

use App\Console\Commands\AwwalPlusMappingReport;
use PHPUnit\Framework\TestCase;

class AwwalPlusMappingReportTest extends TestCase
{
    public function test_it_normalizes_arabic_subject_names_for_exact_matching(): void
    {
        $this->assertSame('اللغه العربيه', AwwalPlusMappingReport::normalizeName("  اللُّغَـة\t\nالعَرَبِيَّة  "));
        $this->assertSame('احمد ابراهيم امال يحيي', AwwalPlusMappingReport::normalizeName("أحمد\u{00A0}إبراهيم  آمال يحيى"));
        $this->assertSame('رياضيات (١)', AwwalPlusMappingReport::normalizeName('رياضيات (١)'));
        $this->assertSame('', AwwalPlusMappingReport::normalizeName(' ـَ '));
    }
}
