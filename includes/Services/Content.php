<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;

final class Content
{
    /** @var array<string, array{title: string, setting_key: string}> */
    public const POLICY_PAGES = [
        'privacy' => ['title' => 'Privacy Policy', 'setting_key' => 'privacy_policy_content'],
        'terms' => ['title' => 'Terms & Conditions', 'setting_key' => 'terms_content'],
        'refund' => ['title' => 'Refund & Cancellation Policy', 'setting_key' => 'refund_policy_content'],
        'shipping' => ['title' => 'Shipping & Delivery Policy', 'setting_key' => 'shipping_policy_content'],
        'grievance' => ['title' => 'Grievance Redressal', 'setting_key' => 'grievance_content'],
        'account-deletion' => ['title' => 'Account Deletion', 'setting_key' => 'account_deletion_content'],
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public static function activeSlides(): array
    {
        $rows = Database::fetchAll(
            "SELECT * FROM hero_slides WHERE status = 'active' ORDER BY display_order ASC, id ASC"
        );
        return array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'subtitle' => $r['subtitle'] ?? null,
            'image' => (string) $r['image'],
            'image_url' => Url::image('slides', (string) $r['image']),
            'button_text' => $r['button_text'] ?? null,
            'button_link' => !empty($r['button_link']) ? Url::safeNextPath((string) $r['button_link'], '/') : null,
        ], $rows);
    }

    /**
     * @return array{items: list<array<string, mixed>>, page: int, page_size: int, total: int}
     */
    public static function publishedBlogs(int $page = 1, int $pageSize = 12): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(50, $pageSize));
        $offset = ($page - 1) * $pageSize;

        $total = (int) Database::fetchValue("SELECT COUNT(*) FROM blog_posts WHERE status = 'published'");
        $rows = Database::fetchAll(
            "SELECT * FROM blog_posts WHERE status = 'published' ORDER BY published_at DESC, id DESC LIMIT {$pageSize} OFFSET {$offset}"
        );

        return [
            'items' => array_map([self::class, 'formatBlog'], $rows),
            'page' => $page,
            'page_size' => $pageSize,
            'total' => $total,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function blogById(int $id, bool $publishedOnly = true): ?array
    {
        $row = Database::fetchOne(
            'SELECT * FROM blog_posts WHERE id = ?' . ($publishedOnly ? " AND status = 'published'" : '') . ' LIMIT 1',
            [$id]
        );
        return $row !== null ? self::formatBlog($row, true) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function blogBySlug(string $slug): ?array
    {
        $row = Database::fetchOne(
            "SELECT * FROM blog_posts WHERE slug = ? AND status = 'published' LIMIT 1",
            [$slug]
        );
        return $row !== null ? self::formatBlog($row, true) : null;
    }

    /**
     * @return array{slug: string, title: string, content: string}|null
     */
    public static function policyPage(string $slug): ?array
    {
        $meta = self::POLICY_PAGES[$slug] ?? null;
        if ($meta === null) {
            return null;
        }
        if ($slug === 'grievance') {
            $name = htmlspecialchars(Settings::get('grievance_officer_name', 'Not specified'), ENT_QUOTES, 'UTF-8');
            $email = htmlspecialchars(Settings::get('grievance_officer_email', ''), ENT_QUOTES, 'UTF-8');
            $phone = htmlspecialchars(Settings::get('grievance_officer_phone', ''), ENT_QUOTES, 'UTF-8');
            $legal = htmlspecialchars(Settings::get('seller_legal_name', Settings::get('site_name', 'ManasFresh')), ENT_QUOTES, 'UTF-8');
            $addr = htmlspecialchars(Settings::get('seller_address', Settings::get('site_address', 'India')), ENT_QUOTES, 'UTF-8');
            $customIntro = HtmlSanitizer::sanitize(Settings::get('grievance_content', ''));
            $html = ($customIntro !== '' ? $customIntro : '<p>In accordance with the Consumer Protection (E-Commerce) Rules, 2020, the details of our Grievance Officer are listed below:</p>')
                . '<ul>'
                . '<li><strong>Name:</strong> ' . $name . '</li>'
                . ($email !== '' ? '<li><strong>Email:</strong> <a href="mailto:' . $email . '">' . $email . '</a></li>' : '')
                . ($phone !== '' ? '<li><strong>Phone:</strong> ' . $phone . '</li>' : '')
                . '<li><strong>Entity:</strong> ' . $legal . '</li>'
                . '<li><strong>Address:</strong> ' . $addr . '</li>'
                . '</ul>'
                . ($customIntro !== '' ? '' : '<p>We acknowledge grievances within 48 hours and aim to resolve them within 30 days from receipt.</p>');
            return ['slug' => $slug, 'title' => $meta['title'], 'content' => $html];
        }

        $content = HtmlSanitizer::sanitize(Settings::get($meta['setting_key'], ''));
        return [
            'slug' => $slug,
            'title' => $meta['title'],
            'content' => $content,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function formatBlog(array $row, bool $includeContent = false): array
    {
        $out = [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'slug' => (string) $row['slug'],
            'excerpt' => $row['excerpt'] ?? null,
            'image' => $row['image'] ?? null,
            'image_url' => !empty($row['image']) ? Url::image('blog', (string) $row['image']) : Url::asset('img/placeholder.jpg'),
            'views' => (int) ($row['views'] ?? 0),
            'published_at' => Time::toApiTimestamp(isset($row['published_at']) ? (string) $row['published_at'] : null),
            'url' => Url::to('blog.php?id=' . (int) $row['id']),
        ];
        if ($includeContent) {
            $out['content'] = HtmlSanitizer::sanitize((string) ($row['content'] ?? ''));
        }
        return $out;
    }
}
