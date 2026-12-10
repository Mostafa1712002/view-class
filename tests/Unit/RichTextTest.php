<?php

namespace Tests\Unit;

use App\Support\HtmlSanitizer;
use App\Support\RichText;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class RichTextTest extends TestCase
{
    public function test_rich_output_sanitizes_forged_markup_and_retains_editor_formatting(): void
    {
        config(['app.url' => 'https://school.example']);
        $input = '<script>bad()</script><iframe>bad</iframe><svg><text>bad</text></svg>'
            .'<h2 dir="rtl" onclick="bad()" style="float:right;display:grid;color:\\72 ed"><mark>Title</mark></h2>'
            .'<a href="java&#9;script:bad()">link</a><img src="data:image/png;base64,abc">'
            .'<img src="https://other.example/storage/a.png"><img src="/storage/%2e%2e/a.png">'
            .'<img src="https://school.example/storage/my%20image.png" onerror="bad()">';
        $rendered = RichText::html(RichText::MARK.$input);

        $this->assertSame('<div class="rich-content"><h2 dir="rtl" style="float:right"><mark>Title</mark></h2>'
            .'<a>link</a><img src="/storage/my%20image.png"></div>', $rendered);
        $this->assertSame('/storage/my%20image.png', RichText::firstImage(RichText::MARK.$input));
        $this->assertSame('<img src="https://other.example/a.png">', HtmlSanitizer::clean('<img src="https://other.example/a.png">'));
    }

    public function test_plain_round_trip_and_rich_text_extraction(): void
    {
        $old = " أ  < ب\r\nالسطر الثاني\r\n ";
        $this->assertSame($old, RichText::fromEditor(RichText::toEditor($old), $old));
        $this->assertSame('أ < ب السطر الثاني', RichText::excerpt($old, 80));
        $this->assertSame("A & B\nC\nD E", RichText::plain(RichText::MARK.'<p>A &amp; B<br>C</p><table><tr><td>D</td><td>E</td></tr></table>'));
        $this->assertSame("أ < ب\nج\n \nد", RichText::fromEditor("<p>أ &lt; ب<br>ج</p>\n<p>&nbsp;</p>\n<p>د</p>\n<p>&nbsp;</p>"));
        $this->assertSame('', RichText::fromEditor('<p>&nbsp;<br></p>'));
        $this->assertSame(RichText::MARK."<pre>a\nb</pre> <strong>c d</strong>", RichText::fromEditor("<pre>a\nb</pre>\n<strong>c\nd</strong>"));
        $this->assertSame(RichText::MARK.'<b>x</b><p>&lt;y&gt;</p>', RichText::append(RichText::MARK.'<b>x</b>', '<y>'));
    }

    public function test_only_an_unstyled_leading_image_at_natural_size_splits(): void
    {
        Storage::fake('public');
        $path = UploadedFile::fake()->image('image.png', 30, 20)->storeAs('bank questions', 'image.png', 'public');
        $url = '/storage/bank%20questions/image.png';
        $this->assertSame(['A < B', $path], RichText::splitLeadingImage(
            RichText::fromEditor('<p><img src="'.$url.'" alt="" width="30" height="20"></p>'."\n".'<p>A &lt; B</p>')
        ));
        foreach (['<img src="'.$url.'" width="20">', '<img src="'.$url.'" style="float:left">', '<p>Text</p><img src="'.$url.'">'] as $html) {
            $rich = RichText::fromEditor($html);
            $this->assertSame([$rich, null], RichText::splitLeadingImage($rich));
        }
    }
}
