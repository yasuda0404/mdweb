<?php

declare(strict_types=1);

namespace Mdweb\Migrate;

/**
 * WordPress のエクスポートファイル(WXR 1.2)の読み取り。
 */
final class Wxr
{
    /** @var array<int, array<string, mixed>> 投稿 ID => 投稿 */
    public array $items = [];

    /** @var array<string, array<string, array{name: string, slug: string, parent: string, description: string}>> taxonomy => slug => term */
    public array $terms = [];

    public string $baseUrl = '';

    public string $title = '';

    public string $description = '';

    public static function load(string $file): self
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($file, \SimpleXMLElement::class, LIBXML_NOCDATA | LIBXML_NONET | LIBXML_PARSEHUGE);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw new \RuntimeException("WXR を読めません: {$file}");
        }

        $ns = $xml->getNamespaces(true);
        $wxr = new self();
        $channel = $xml->channel;
        $wp = $channel->children($ns['wp']);
        $wxr->baseUrl = rtrim((string) $wp->base_site_url, '/');
        $wxr->title = trim((string) $channel->title);
        $wxr->description = trim((string) $channel->description);

        foreach ($wp->category as $c) {
            $wxr->terms['category'][(string) $c->category_nicename] = [
                'name' => (string) $c->cat_name,
                'slug' => (string) $c->category_nicename,
                'parent' => (string) $c->category_parent,
                'description' => (string) $c->category_description,
            ];
        }
        foreach ($wp->term as $t) {
            $wxr->terms[(string) $t->term_taxonomy][(string) $t->term_slug] = [
                'name' => (string) $t->term_name,
                'slug' => (string) $t->term_slug,
                'parent' => (string) $t->term_parent,
                'description' => (string) $t->term_description,
            ];
        }

        foreach ($channel->item as $item) {
            $w = $item->children($ns['wp']);
            $meta = [];
            foreach ($w->postmeta as $pm) {
                $meta[(string) $pm->meta_key] = (string) $pm->meta_value;
            }
            $terms = [];
            foreach ($item->category as $c) {
                $terms[(string) $c['domain']][] = (string) $c['nicename'];
            }
            $link = (string) $item->link;
            $id = (int) $w->post_id;
            $wxr->items[$id] = [
                'id' => $id,
                'type' => (string) $w->post_type,
                'status' => (string) $w->status,
                'title' => trim((string) $item->title),
                'slug' => rawurldecode((string) $w->post_name),
                'link' => $link,
                'path' => (string) parse_url($link, PHP_URL_PATH),
                'lang' => preg_match('~^/en(/|$)~', (string) parse_url($link, PHP_URL_PATH)) ? 'en' : 'ja',
                'date' => (string) $w->post_date,
                'modified' => (string) $w->post_modified,
                'parent' => (int) $w->post_parent,
                'menu_order' => (int) $w->menu_order,
                'content' => (string) $item->children($ns['content'])->encoded,
                'excerpt' => trim((string) $item->children($ns['excerpt'])->encoded),
                'attachment_url' => (string) $w->attachment_url,
                'meta' => $meta,
                'terms' => $terms,
            ];
        }
        return $wxr;
    }

    /** 添付ファイル ID → サイト内 URL(/uploads/...)。見つからなければ null。 */
    public function attachmentPath(int $id): ?string
    {
        $item = $this->items[$id] ?? null;
        if ($item === null || $item['type'] !== 'attachment') {
            return null;
        }
        $file = $item['meta']['_wp_attached_file'] ?? '';
        return $file !== '' ? '/uploads/' . ltrim($file, '/') : null;
    }

    /**
     * 投稿に添付された画像(ギャラリー用)。menu_order → ID の順。
     * @return list<array{path: string, alt: string, title: string}>
     */
    public function attachedImages(int $parentId): array
    {
        $images = [];
        foreach ($this->items as $item) {
            if ($item['type'] !== 'attachment' || $item['parent'] !== $parentId) {
                continue;
            }
            $path = $this->attachmentPath($item['id']);
            if ($path === null || !preg_match('/\.(jpe?g|png|gif|webp|svg)$/i', $path)) {
                continue;
            }
            $images[] = [
                'path' => $path,
                'alt' => $item['meta']['_wp_attachment_image_alt'] ?? '',
                'title' => $item['title'],
                'order' => [$item['menu_order'], $item['id']],
            ];
        }
        usort($images, static fn ($a, $b) => $a['order'] <=> $b['order']);
        return array_map(static fn ($i) => ['path' => $i['path'], 'alt' => $i['alt'], 'title' => $i['title']], $images);
    }
}
