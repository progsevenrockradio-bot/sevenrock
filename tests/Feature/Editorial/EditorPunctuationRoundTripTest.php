<?php

namespace Tests\Feature\Editorial;

use App\Support\WordPressContent;
use Tests\TestCase;

class EditorPunctuationRoundTripTest extends TestCase
{
    public function test_reopening_and_saving_does_not_multiply_encoded_quotes(): void
    {
        $content = ['<p>Idol canta &amp;amp;amp;quot;White Wedding&amp;amp;amp;quot; y &amp;#039;Rebel Yell&amp;#039;.</p>'];
        for ($i = 0; $i < 5; $i++) {
            $blocks = WordPressContent::toEditorBlocks($content);
            $this->assertSame('Idol canta "White Wedding" y \'Rebel Yell\'.', $blocks[0]['value']);
            $content = WordPressContent::toRenderableBlocks($blocks);
            $this->assertStringNotContainsString('&amp;quot;', implode('', $content));
        }
    }

    public function test_headings_and_quotes_recover_punctuation_without_decoding_markup(): void
    {
        $blocks = WordPressContent::toEditorBlocks([
            '<h2>&amp;quot;Billy Idol&amp;quot;</h2>',
            '<blockquote><p>&amp;quot;Rock&amp;quot;</p></blockquote>',
            '<p>&amp;lt;script&amp;gt; y &amp;quot;texto&amp;quot;</p>',
        ]);
        $this->assertSame('"Billy Idol"', $blocks[0]['value']);
        $this->assertSame('"Rock"', $blocks[1]['value']);
        $this->assertStringNotContainsString('<script>', $blocks[2]['value']);
        $this->assertStringContainsString('"texto"', $blocks[2]['value']);
    }
}
