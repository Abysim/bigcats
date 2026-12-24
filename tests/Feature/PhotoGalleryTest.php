<?php

namespace Tests\Feature;

use App\Models\Photo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The photo gallery page. How the grid closes the gaps is up to its script, which these tests don't run. */
class PhotoGalleryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_photo_that_fails_before_the_script_runs_hides_itself(): void
    {
        Photo::factory()->count(3)->create();
        Photo::factory()->create(['is_published' => false, 'name' => 'Приховане фото']);

        $html = $this->get('/photos')->assertOk()->assertDontSee('Приховане фото')->getContent();

        $this->assertSame(3, preg_match_all('#<a [^>]*class="photo-item"[^>]*>\s*<img [^>]*>\s*</a>#u', $html, $photos));
        foreach ($photos[0] as $photo) {
            $this->assertStringContainsString("onerror=\"this.closest('.photo-item').style.display = 'none'\"", $photo);
            $this->assertStringContainsString('loading="lazy"', $photo);
        }
    }
}
