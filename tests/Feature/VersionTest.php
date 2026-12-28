<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_changelog_and_the_version_file_agree()
    {
        $version = trim((string) file_get_contents(base_path('VERSION')));
        preg_match_all('/^## (.+)$/m', (string) file_get_contents(base_path('CHANGELOG.md')), $headings);
        // What is on main and in no release yet
        $entries = array_values(array_filter($headings[1], fn (string $heading, int $i) => $i > 0 || $heading !== 'Unreleased', ARRAY_FILTER_USE_BOTH));

        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version);
        $this->assertSame($version, config('app.version'));
        $this->assertStringStartsWith($version.' — ', $entries[0]);

        foreach ($entries as $i => $entry) {
            $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+ — \d{4}-\d{2}-\d{2}$/', $entry);
            if ($i > 0) {
                $this->assertTrue(version_compare(strtok($entry, ' '), strtok($entries[$i - 1], ' '), '<'), "{$entry} comes after {$entries[$i - 1]}");
            }
        }
    }

    public function test_the_notes_of_a_release_come_from_the_changelog()
    {
        $notes = $this->release('1.1.0', "# Changelog\n\n## 1.1.0 — 2027-01-31\n\n- New, see [Git](docs/git.md#ssh)\n\n### Fixed\n\n- A bug\n\n## 1.0.0 — 2026-12-28\n\nOld\n", '1.1.0');

        $this->assertSame(0, $notes->exitCode(), $notes->errorOutput());
        $this->assertSame("- New, see [Git](https://github.com/acme/hub/blob/1.1.0/docs/git.md#ssh)\n\n### Fixed\n\n- A bug\n", $notes->output());
    }

    public function test_a_release_that_does_not_hold_together_is_refused()
    {
        $entry = "## 1.1.0 — 2027-01-31\n\n- New\n";

        foreach ([
            ['1.1.0', $entry, '1.2.0', 'The tag is 1.2.0 and VERSION says 1.1.0'],
            ['1.2.0', $entry, 'v1.2.0', 'The newest entry of CHANGELOG.md is 1.1.0'],
            ['1.1.0', "## Unreleased\n\n- Newer\n\n".$entry, '1.1.0', '"Unreleased"'],
            ['1.1.0', "## 1.1.0 — 2027-01-31\n\n## 1.0.0 — 2026-12-28\n\nOld\n", '1.1.0', 'says nothing about 1.1.0'],
            ['1.1', $entry, '1.1', 'three numbers'],
        ] as [$version, $changelog, $tag, $why]) {
            $refused = $this->release($version, $changelog, $tag);

            $this->assertSame(1, $refused->exitCode(), $why);
            $this->assertSame('', $refused->output());
            $this->assertStringContainsString($why, $refused->errorOutput());
        }
    }

    public function test_the_version_is_shown_to_whoever_is_signed_in()
    {
        config(['app.version' => '1.2.3']);

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('version', null));
        $this->actingAs(User::factory()->create())->get('/projects')->assertInertia(fn (Assert $page) => $page->where('version', '1.2.3'));
    }

    private function release(string $version, string $changelog, string $tag): ProcessResult
    {
        $directory = sys_get_temp_dir().'/hub-release-'.bin2hex(random_bytes(6));
        mkdir($directory.'/tools', 0700, true);
        copy(base_path('tools/release-notes.sh'), $directory.'/tools/release-notes.sh');
        file_put_contents($directory.'/VERSION', $version."\n");
        file_put_contents($directory.'/CHANGELOG.md', $changelog);

        try {
            return Process::env(['GITHUB_REPOSITORY' => 'acme/hub'])->run(['sh', $directory.'/tools/release-notes.sh', $tag]);
        } finally {
            Process::run(['rm', '-rf', $directory]);
        }
    }
}
