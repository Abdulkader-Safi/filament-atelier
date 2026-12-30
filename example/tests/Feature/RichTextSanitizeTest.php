<?php

declare(strict_types=1);

use App\Blocks\RichTextBlock as HostRichTextBlock;
use App\Models\User;
use Livewire\Livewire;
use Safi\Atelier\BlockRegistry;
use Safi\Atelier\Blocks\RichTextBlock;
use Safi\Atelier\Filament\Pages\PageEditor;
use Safi\Atelier\Models\Page;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// The package block and the example app's own version of it each have a view.
dataset('rich text blocks', [
    'package' => RichTextBlock::class,
    'host app' => HostRichTextBlock::class,
]);

function richTextPage(string $body): Page
{
    $page = Page::create(['title' => 'Rich text', 'draft_content' => [[
        'id' => 'b_text',
        'type' => 'rich-text',
        'attributes' => ['body' => ['en' => $body]],
        'children' => [],
    ]]]);

    $page->setSlugs(['en' => 'rich-text', 'ar' => 'rich-text']);

    return $page;
}

it('strips script from rich text on the public page and the preview', function (string $block) {
    app(BlockRegistry::class)->register($block);

    $page = richTextPage(
        '<p>Safe copy</p><script>alert("xss-tag")</script>'
        .'<img src="/a.png" onerror="alert(\'xss-handler\')">'
        .'<a href="javascript:alert(\'xss-link\')">Link</a>'
    );
    $page->publish();

    actingAs(User::factory()->create());
    $preview = Livewire::test(PageEditor::class, ['record' => $page->getKey()])->instance()->getShareUrlProperty();

    foreach (['/rich-text', $preview] as $url) {
        get($url)
            ->assertOk()
            ->assertSee('Safe copy')
            ->assertDontSee('xss-tag', escape: false)
            ->assertDontSee('xss-handler', escape: false)
            ->assertDontSee('xss-link', escape: false);
    }
})->with('rich text blocks');

it('keeps the formatting the rich editor produces', function (string $block) {
    app(BlockRegistry::class)->register($block);

    $body = '<h2>Title</h2><p style="text-align:center"><strong>Bold</strong> <em>it</em> <u>under</u> <s>gone</s></p>'
        .'<ul><li><p>One</p></li></ul><blockquote><p>Quote</p></blockquote><pre><code>code</code></pre>'
        .'<p><a target="_blank" rel="noopener" href="/contact">Contact</a></p>'
        .'<table><tbody><tr><td colspan="2"><p>Cell</p></td></tr></tbody></table>'
        .'<img src="/storage/a.png" alt="Alt" />';

    richTextPage($body)->publish();

    expect(get('/rich-text')->assertOk()->getContent())->toContain($body);
})->with('rich text blocks');

it('cannot be bypassed by a crafted editor request', function () {
    app(BlockRegistry::class)->register(RichTextBlock::class);
    actingAs(User::factory()->create());

    $page = richTextPage('<p>Before</p>');

    // Livewire state is client-controlled, so skip the rich editor entirely.
    Livewire::test(PageEditor::class, ['record' => $page->getKey()])
        ->set('tree.0.attributes.body.en', '<p>After</p><script>alert("xss-tag")</script>')
        ->call('duplicateBlock', 'b_text')
        ->call('publish');

    get('/rich-text')->assertOk()->assertSee('After')->assertDontSee('xss-tag', escape: false);
});
