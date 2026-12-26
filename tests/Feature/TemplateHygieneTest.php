<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Editor database extensions can write a connection marker into the open file
 * (for example "-- Active: <id>@@<host>@<port>@<database>"). Blade prints such a
 * line as page text, so it would show the host and database name to every visitor.
 */
class TemplateHygieneTest extends TestCase
{
    private const MARKER = '/^\s*--\s*Active:|\d{10,}@@[A-Za-z0-9.\-]+@\d{2,5}@|@@(?:127\.0\.0\.1|localhost)@\d+/m';

    public function test_the_marker_pattern_recognises_the_format_editor_extensions_write(): void
    {
        $this->assertMatchesRegularExpression(self::MARKER, "-- Active: 1767537137339@@127.0.0.1@3306@some_database\n@extends('layouts.error')");
        $this->assertMatchesRegularExpression(self::MARKER, "x\n  -- Active: 1700000000000@@db.internal@3307@other");
        $this->assertDoesNotMatchRegularExpression(self::MARKER, "{{-- a Blade comment --}}\n<p>Sales -- Active stations</p>\n<a href=\"mailto:ops@example.com\">");
    }

    public function test_no_template_or_front_end_source_carries_a_connection_marker(): void
    {
        $hits = [];
        foreach ([resource_path('views'), resource_path('js'), resource_path('css'), app_path(), config_path(), base_path('routes'), lang_path()] as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            foreach (File::allFiles($dir) as $file) {
                if (preg_match(self::MARKER, (string) file_get_contents($file->getPathname()))) {
                    $hits[] = str_replace('\\', '/', $file->getRelativePathname());
                }
            }
        }

        $this->assertSame([], $hits, 'Remove the editor connection marker from these files');
    }

    public function test_the_report_preparing_page_renders_without_a_connection_marker(): void
    {
        $html = view('errors.report-preparing', [
            'reason' => 'busy',
            'reportName' => 'Item Sales',
            'retryAfter' => 5,
            'schedule' => [5, 10, 20],
        ])->render();

        $this->assertStringContainsString('Item Sales will start shortly', $html);
        $this->assertDoesNotMatchRegularExpression(self::MARKER, $html);
        $this->assertStringStartsWith('<!doctype html>', strtolower(ltrim($html)), 'nothing is printed before the document starts');
    }
}
