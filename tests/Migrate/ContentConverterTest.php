<?php

declare(strict_types=1);

namespace Mdweb\Tests\Migrate;

use Mdweb\Migrate\ContentConverter;
use PHPUnit\Framework\TestCase;

final class ContentConverterTest extends TestCase
{
    private function converter(array $gallery = []): ContentConverter
    {
        return new ContentConverter('xooms.co.jp', static fn (int $id) => $gallery[$id] ?? []);
    }

    private function convert(string $html, string $pageUrl = 'https://xooms.co.jp/project/foo/', ?ContentConverter $c = null): string
    {
        return ($c ?? $this->converter())->convert($html, $pageUrl, 1);
    }

    public function testParagraphsAndLineBreaks(): void
    {
        $md = $this->convert("一段落目\n二行目\n\n二段落目");
        $this->assertSame("一段落目\\\n二行目\n\n二段落目\n", $md);
    }

    public function testCaptionBecomesImageTitleAndCameraTextIsDropped(): void
    {
        $md = $this->convert(
            '[caption id="attachment_1" align="aligncenter" width="1001"]<img class="size-large wp-image-1" src="http://xooms.co.jp/wp2/wp-content/uploads/2013/08/a-1024x576.jpg" alt="オフィス" width="1001" height="563" srcset="x 1x" /> 元町オフィス[/caption]'
            . "\n\n" . '[caption id="attachment_2"]<img src="http://xooms.co.jp/wp2/wp-content/uploads/2017/08/b.jpg" alt="OLYMPUS DIGITAL CAMERA" /> OLYMPUS DIGITAL CAMERA[/caption]',
        );
        $this->assertStringContainsString('![オフィス](/uploads/2013/08/a-1024x576.jpg "元町オフィス")', $md);
        $this->assertStringContainsString('![](/uploads/2017/08/b.jpg)', $md);
        $this->assertStringNotContainsString('OLYMPUS', $md);
    }

    public function testImageTitlesNotFromCaptionAreDropped(): void
    {
        $md = $this->convert('<img src="https://xooms.co.jp/wp2/wp-content/uploads/a.jpg" title="DSC0001" alt="a">');
        $this->assertSame("![a](/uploads/a.jpg)\n", $md);
    }

    public function testUrlMapping(): void
    {
        $c = $this->converter();
        $page = 'https://xooms.co.jp/about-us/';
        $this->assertSame('/about-us/access/', $c->mapUrl('./access/', $page));
        $this->assertSame('/solutions/', $c->mapUrl('../solutions/', $page));
        $this->assertSame('/project/bar/', $c->mapUrl('http://xooms.co.jp/project/bar/', $page));
        $this->assertSame('/uploads/2013/08/%E5%86%99%E7%9C%9F.jpg', $c->mapUrl('http://xooms.co.jp/wp2/wp-content/uploads/2013/08/写真.jpg', $page));
        $this->assertSame('https://example.com/a', $c->mapUrl('https://example.com/a', $page));
        $this->assertSame('mailto:a@example.com', $c->mapUrl('mailto:a@example.com', $page));
        $this->assertSame('#top', $c->mapUrl('#top', $page));
        $this->assertSame(['2013/08/写真.jpg' => true], $c->uploads);

        $this->assertSame('http://xooms.co.jp/wp2/?p=1', $c->mapUrl('http://xooms.co.jp/wp2/?p=1', $page));
        $this->assertContains('旧 WordPress 本体への URL: http://xooms.co.jp/wp2/?p=1', $c->warnings);
    }

    public function testVideoEmbeds(): void
    {
        $md = $this->convert(
            "本文\n\n"
            . '<iframe width="560" height="315" src="https://www.youtube.com/embed/8EIX7yYiOKw" frameborder="0" allowfullscreen></iframe>' . "\n\n"
            . '[media url="https://vimeo.com/12911582" width="600" height="400"]' . "\n"
            . "https://www.youtube.com/watch?v=abcdefGHIJ1\n"
            . '<script type="text/javascript" src="http://ext.nicovideo.jp/thumb_watch/sm28625533?w=490&h=307"></script><noscript><a href="http://www.nicovideo.jp/watch/sm28625533">動画</a></noscript>',
        );
        $this->assertSame(
            "本文\n\n::: youtube 8EIX7yYiOKw\n:::\n\n::: vimeo 12911582\n:::\n\n::: youtube abcdefGHIJ1\n:::\n\n::: niconico sm28625533\n:::\n",
            $md,
        );
    }

    public function testGalleryUsesAttachedImagesWithLimit(): void
    {
        $c = $this->converter([1 => [
            ['path' => '/uploads/a.jpg', 'alt' => 'A', 'title' => 'a'],
            ['path' => '/uploads/b.jpg', 'alt' => '', 'title' => 'b'],
            ['path' => '/uploads/c.jpg', 'alt' => '', 'title' => 'c'],
        ]]);
        $md = $this->convert('[custom_gallery style="1" source="post" limit="2"]', c: $c);
        $this->assertSame("::: gallery\n![A](/uploads/a.jpg)\n![](/uploads/b.jpg)\n:::\n", $md);
        $this->assertSame(['a.jpg', 'b.jpg'], array_keys($c->uploads));
    }

    public function testColumnsAreSplitIntoRows(): void
    {
        $md = $this->convert(
            '[column size="1-5" last="0"]住所[/column][column size="4-5" last="1"]神戸市[button link="./access/" color="#22AC38"]アクセス[/button][/column]'
            . "\n" . '[column size="1-5"]Tel[/column][column size="4-5"]078[/column]',
            'https://xooms.co.jp/about-us/',
        );
        $this->assertSame(
            "::: columns 1-5 4-5\n住所\n\n---\n\n神戸市[アクセス](/about-us/access/)\n:::\n\n::: columns 1-5 4-5\nTel\n\n---\n\n078\n:::\n",
            $md,
        );
    }

    public function testNoteMapAndList(): void
    {
        $md = $this->convert(
            '[list style="note"]<ul><li>阪急</li><li>JR</li></ul>[/list]' . "\n\n"
            . '[note color="#AAAAAA"]徒歩１分。[/note]' . "\n\n"
            . '[gmap width="600" height="400" address="神戸市中央区元町通5-3-16"]',
        );
        $this->assertSame("- 阪急\n- JR\n\n::: note\n徒歩１分。\n:::\n\n::: map 神戸市中央区元町通5-3-16\n:::\n", $md);
    }

    public function testUnknownTagsAndShortcodes(): void
    {
        $c = $this->converter();
        $md = $this->convert('京都<kick>)</kick> [unknown_sc foo="1"]', c: $c);
        $this->assertSame("京都) \\[unknown\\_sc foo=\"1\"\\]\n", $md, '残ったショートコードは文字として表示される');
        $this->assertContains('未対応のショートコード [unknown_sc] が残っています', $c->warnings);
    }
}
