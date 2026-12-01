<?php
/**
 * ECOMSHOOT - Automated Markdown Publishing & Synchronization Service
 * Generates and manages public-facing atomic Markdown (.md) documents
 * stored under /content/blogs/{id}.md
 */

class MarkdownGenerator {

    private const DIR_TYPE_MAP = [
        'pages' => 'page',
        'services' => 'service',
        'resources' => 'guide',
        'business' => 'guide',
    ];

    /**
     * Get the root directory for all Markdown documents under /content
     */
    public static function getContentRoot(): string {
        return defined('CONTENT_PATH') ? CONTENT_PATH : ROOT_PATH . '/content';
    }

    /**
     * Get the absolute storage directory for published blog Markdown documents
     */
    public static function getContentDir(): string {
        $dir = self::getContentRoot() . '/blogs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * Get the physical file path for a given blog ID
     */
    public static function getFilePath(int $blogId): string {
        return self::getContentDir() . '/' . $blogId . '.md';
    }

    /**
     * Resolve an existing blog Markdown file on disk, preferring custom {slug}.md over {id}.md
     */
    public static function resolveExistingBlogFilePath(int $blogId, ?string $slug = null): ?string {
        if ($slug === null && $blogId > 0) {
            try {
                $db = Database::getInstance()->getConnection();
                $stmt = $db->prepare("SELECT slug FROM blogs WHERE id = :id LIMIT 1");
                $stmt->execute(['id' => $blogId]);
                $slug = $stmt->fetchColumn() ?: '';
            } catch (Exception $e) {
                $slug = '';
            }
        }

        if (!empty($slug)) {
            $slugPath = self::getContentDir() . '/' . $slug . '.md';
            if (file_exists($slugPath) && is_file($slugPath) && filesize($slugPath) > 0) {
                return $slugPath;
            }
        }

        $idPath = self::getFilePath($blogId);
        if (file_exists($idPath) && is_file($idPath) && filesize($idPath) > 0) {
            return $idPath;
        }

        return null;
    }

    /**
     * Check if a generated or custom Markdown file exists on disk
     */
    public static function hasFile(int $blogId, ?string $slug = null): bool {
        return self::resolveExistingBlogFilePath($blogId, $slug) !== null;
    }

    /**
     * Retrieve the last modified timestamp of the blog Markdown file
     */
    public static function getLastGeneratedTime(int $blogId, ?string $slug = null): ?int {
        $path = self::resolveExistingBlogFilePath($blogId, $slug);
        return $path ? filemtime($path) : null;
    }

    /**
     * Read the raw content of the custom or generated Markdown file
     */
    public static function getFileContent(int $blogId, ?string $slug = null): ?string {
        $path = self::resolveExistingBlogFilePath($blogId, $slug);
        if ($path) {
            $content = file_get_contents($path);
            return ($content !== false) ? $content : null;
        }
        return null;
    }

    /**
     * Atomically write content to a target file path
     */
    private static function writeAtomicFile(string $targetPath, string $content): bool {
        $dir = dirname($targetPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $tempPath = $targetPath . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tempPath, $content, LOCK_EX) === false) {
            return false;
        }

        if (!rename($tempPath, $targetPath)) {
            @unlink($tempPath);
            return false;
        }

        return true;
    }

    /**
     * Extract a clean document title from Markdown heading or fallback to slug
     */
    private static function extractMarkdownTitle(string $content, string $fallbackSlug): string {
        if (preg_match('/^#\s+(.+)$/m', $content, $matches)) {
            $heading = trim(preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $matches[1]));
            if ($heading !== '') {
                return mb_substr($heading, 0, 200);
            }
        }
        return ucwords(str_replace('-', ' ', $fallbackSlug));
    }

    /**
     * Accept custom .md files from /content into the database when disk files are newer or forced
     */
    public static function syncCustomFilesToDb(bool $forceAcceptDisk = false): array {
        $stats = ['blogs_synced' => 0, 'docs_synced' => 0];

        try {
            $db = Database::getInstance()->getConnection();
            $root = self::getContentRoot();

            // 1. Sync custom blog .md files into blogs.markdown_content
            $blogDir = $root . '/blogs';
            if (is_dir($blogDir)) {
                $blogStmt = $db->prepare("SELECT id, slug, markdown_content, updated_at FROM blogs WHERE slug = :slug LIMIT 1");
                $updBlog = $db->prepare("UPDATE blogs SET markdown_content = :md, updated_at = FROM_UNIXTIME(:mt) WHERE id = :id");

                foreach (glob($blogDir . '/*.md') ?: [] as $filePath) {
                    $slug = pathinfo($filePath, PATHINFO_FILENAME);
                    if ($slug === '' || ctype_digit($slug)) {
                        continue;
                    }

                    $blogStmt->execute(['slug' => $slug]);
                    $blog = $blogStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$blog) {
                        continue;
                    }

                    $mtime = (int) filemtime($filePath);
                    $dbTime = !empty($blog['updated_at']) ? strtotime($blog['updated_at']) : 0;
                    $content = file_get_contents($filePath);
                    if ($content === false || $content === '') {
                        continue;
                    }

                    if ($forceAcceptDisk || $mtime > $dbTime) {
                        $updBlog->execute([
                            'md' => $content,
                            'mt' => $mtime,
                            'id' => (int) $blog['id']
                        ]);
                        $stats['blogs_synced']++;
                    }
                }
            }

            // 2. Sync custom pages, services, resources, and business .md files into markdown_documents
            $findDoc = $db->prepare("SELECT id, slug, related_type, updated_at FROM markdown_documents WHERE slug = :slug LIMIT 1");
            $updDoc = $db->prepare(
                "UPDATE markdown_documents SET title = :title, content = :content, related_type = :type, status = 'published', updated_at = FROM_UNIXTIME(:mt) WHERE id = :id"
            );
            $insDoc = $db->prepare(
                "INSERT INTO markdown_documents (title, slug, content, status, related_type, created_at, updated_at) VALUES (:title, :slug, :content, 'published', :type, FROM_UNIXTIME(:mt), FROM_UNIXTIME(:mt))"
            );

            $aliasSlugs = [
                'services' => 'services-catalog',
                'contact' => 'contact-guidelines',
            ];

            foreach (self::DIR_TYPE_MAP as $folder => $relatedType) {
                $dirPath = $root . '/' . $folder;
                if (!is_dir($dirPath)) {
                    continue;
                }

                foreach (glob($dirPath . '/*.md') ?: [] as $filePath) {
                    $slug = strtolower(pathinfo($filePath, PATHINFO_FILENAME));
                    if ($slug === '') {
                        continue;
                    }

                    $content = file_get_contents($filePath);
                    if ($content === false || $content === '') {
                        continue;
                    }

                    $mtime = (int) filemtime($filePath);
                    $title = self::extractMarkdownTitle($content, $slug);

                    $targetSlugs = [$slug];
                    if ($folder === 'pages' && isset($aliasSlugs[$slug])) {
                        $findDoc->execute(['slug' => $aliasSlugs[$slug]]);
                        if ($findDoc->fetch(PDO::FETCH_ASSOC)) {
                            $targetSlugs[] = $aliasSlugs[$slug];
                        }
                    }

                    foreach ($targetSlugs as $targetSlug) {
                        $findDoc->execute(['slug' => $targetSlug]);
                        $existing = $findDoc->fetch(PDO::FETCH_ASSOC);

                        if ($existing) {
                            $dbTime = !empty($existing['updated_at']) ? strtotime($existing['updated_at']) : 0;
                            if ($forceAcceptDisk || $mtime > $dbTime) {
                                $updDoc->execute([
                                    'title' => $title,
                                    'content' => $content,
                                    'type' => $relatedType,
                                    'mt' => $mtime,
                                    'id' => (int) $existing['id']
                                ]);
                                $stats['docs_synced']++;
                            }
                        } else {
                            $insDoc->execute([
                                'title' => $title,
                                'slug' => $targetSlug,
                                'content' => $content,
                                'type' => $relatedType,
                                'mt' => $mtime
                            ]);
                            $stats['docs_synced']++;
                        }
                    }
                }
            }
        } catch (Exception $e) {
            error_log('MarkdownGenerator::syncCustomFilesToDb Error: ' . $e->getMessage());
        }

        return $stats;
    }

    /**
     * Resolve canonical /content file path for a markdown_documents record and write updates to disk
     */
    public static function syncDocumentToDisk(string $slug, string $content, string $relatedType = 'guide', string $status = 'published'): bool {
        if ($status !== 'published' || trim($slug) === '') {
            return false;
        }

        $root = self::getContentRoot();
        $cleanSlug = strtolower(trim($slug));

        // Alias mapping when editing legacy DB alias slugs
        $aliasToDisk = [
            'services-catalog' => $root . '/pages/services.md',
            'contact-guidelines' => $root . '/pages/contact.md',
        ];
        if (isset($aliasToDisk[$cleanSlug]) && file_exists($aliasToDisk[$cleanSlug])) {
            $targetPath = $aliasToDisk[$cleanSlug];
        } else {
            // Prefer an existing file on disk across known content folders
            $targetPath = null;
            foreach (['pages', 'services', 'blogs', 'resources', 'business'] as $folder) {
                $candidate = $root . '/' . $folder . '/' . $cleanSlug . '.md';
                if (file_exists($candidate)) {
                    $targetPath = $candidate;
                    break;
                }
            }

            if ($targetPath === null) {
                $folderMap = ['page' => 'pages', 'service' => 'services', 'blog' => 'blogs'];
                $folder = $folderMap[strtolower($relatedType)] ?? 'resources';
                $targetPath = $root . '/' . $folder . '/' . $cleanSlug . '.md';
            }
        }

        if (!self::writeAtomicFile($targetPath, $content)) {
            return false;
        }

        try {
            $mtime = (int) filemtime($targetPath);
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare("UPDATE markdown_documents SET updated_at = FROM_UNIXTIME(:mt) WHERE slug = :slug");
            $stmt->execute(['mt' => $mtime, 'slug' => $cleanSlug]);
        } catch (Exception $e) {}

        return true;
    }

    /**
     * Delete the generated Markdown file for a blog (when unpublished or deleted)
     */
    public static function delete(int $blogId): bool {
        $path = self::getFilePath($blogId);
        if (file_exists($path)) {
            return @unlink($path);
        }
        return true;
    }

    /**
     * Generate or regenerate the atomic Markdown document for a specific blog
     */
    public static function generate(int $blogId): bool {
        if ($blogId <= 0) {
            return false;
        }

        try {
            $db = Database::getInstance()->getConnection();

            // Fetch blog with category
            $stmt = $db->prepare(
                "SELECT b.*, c.name as category_name, c.slug as category_slug 
                 FROM blogs b 
                 LEFT JOIN blog_categories c ON b.category_id = c.id 
                 WHERE b.id = :id LIMIT 1"
            );
            $stmt->execute(['id' => $blogId]);
            $blog = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$blog) {
                return false;
            }

            // Only published blogs should have public Markdown documents
            if ($blog['status'] !== 'published') {
                self::delete($blogId);
                return false;
            }

            // Fetch assigned tags
            $tStmt = $db->prepare(
                "SELECT t.name, t.slug 
                 FROM blog_tags t 
                 JOIN blog_tag_relations r ON t.id = r.tag_id 
                 WHERE r.blog_id = :bid 
                 ORDER BY t.name ASC"
            );
            $tStmt->execute(['bid' => $blogId]);
            $tags = $tStmt->fetchAll(PDO::FETCH_ASSOC);
            $tagNames = array_column($tags, 'name');

            // Production Base URL
            $baseUrl = rtrim(get_setting('site_base_url', BASE_URL), '/');
            $htmlUrl = blog_url($blog['slug'] ?? $blogId);
            $mdUrl = blog_md_url($blog['slug'] ?? $blogId);

            // Resolve full image URL
            $featImg = $blog['featured_image'] ?: 'assets/images/portfolio/portfolio-1.jpg';
            $fullImgUrl = (strpos($featImg, 'http') === 0) ? $featImg : $baseUrl . '/' . ltrim($featImg, '/');

            // Format dates
            $pubDate = !empty($blog['published_at']) ? date('Y-m-d', strtotime($blog['published_at'])) : date('Y-m-d');
            $modDate = !empty($blog['updated_at']) ? date('c', strtotime($blog['updated_at'])) : date('c');

            // Parse FAQs
            $faqs = json_decode($blog['faqs_json'] ?? '[]', true) ?: [];

            // Parse Internal Links
            $internalLinks = json_decode($blog['internal_links_json'] ?? '[]', true) ?: [];

            // Build YAML Frontmatter
            $lines = [];
            $lines[] = '---';
            $lines[] = 'title: ' . json_encode($blog['title'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = 'summary: ' . json_encode($blog['excerpt'] ?? '', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = 'author: ' . json_encode($blog['author_name'] ?? 'Marcus Vance', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = 'author_designation: ' . json_encode($blog['author_role'] ?? 'Commercial Photography Director', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = 'published_date: ' . json_encode($pubDate);
            $lines[] = 'modified_date: ' . json_encode($modDate);
            $lines[] = 'read_time: ' . json_encode($blog['read_time'] ?? '5 min read');
            $lines[] = 'category: ' . json_encode($blog['category_name'] ?: 'Strategy', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            
            // Format Tags
            if (!empty($tagNames)) {
                $lines[] = 'tags:';
                foreach ($tagNames as $tn) {
                    $lines[] = '  - ' . json_encode($tn, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            } else {
                $lines[] = 'tags: []';
            }

            $lines[] = 'featured_image: ' . json_encode($fullImgUrl, JSON_UNESCAPED_SLASHES);
            if (!empty($blog['featured_image_alt'])) {
                $lines[] = 'featured_image_alt: ' . json_encode($blog['featured_image_alt'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if (!empty($blog['featured_image_caption'])) {
                $lines[] = 'featured_image_caption: ' . json_encode($blog['featured_image_caption'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            $lines[] = 'canonical_html_url: ' . json_encode($htmlUrl, JSON_UNESCAPED_SLASHES);
            $lines[] = 'markdown_url: ' . json_encode($mdUrl, JSON_UNESCAPED_SLASHES);
            $lines[] = '---';
            $lines[] = '';

            // Article Heading & Summary
            $lines[] = '# ' . $blog['title'];
            $lines[] = '';
            if (!empty($blog['excerpt'])) {
                $lines[] = '> ' . $blog['excerpt'];
                $lines[] = '';
            }

            // Article Body Content: prefer clean $blog['content']
            $bodyContent = '';
            if (!empty($blog['content'])) {
                if (($blog['content_format'] ?? 'markdown') === 'html' || preg_match('/<[a-z][\s\S]*>/i', $blog['content'])) {
                    $bodyContent = trim(HtmlToMarkdown::convert($blog['content']));
                } else {
                    $bodyContent = trim($blog['content']);
                }
            } elseif (!empty($blog['markdown_content'])) {
                $rawMd = trim($blog['markdown_content']);
                // Strip existing YAML frontmatter if present
                while (preg_match('/^---\s*\n.*?\n---\s*\n?/s', $rawMd, $matches)) {
                    $rawMd = trim(substr($rawMd, strlen($matches[0])));
                }
                $bodyContent = trim($rawMd);
            }

            if (!empty($bodyContent)) {
                $lines[] = $bodyContent;
                $lines[] = '';
            }

            // Append FAQs if present
            if (!empty($faqs)) {
                $lines[] = '## Frequently Asked Questions';
                $lines[] = '';
                foreach ($faqs as $faq) {
                    if (!empty($faq['question']) && !empty($faq['answer'])) {
                        $lines[] = '### ' . trim($faq['question']);
                        $lines[] = '';
                        $lines[] = trim($faq['answer']);
                        $lines[] = '';
                    }
                }
            }

            // Append Internal Links if present
            if (!empty($internalLinks)) {
                $lines[] = '## Recommended Production Services';
                $lines[] = '';
                foreach ($internalLinks as $link) {
                    if (!empty($link['anchor']) && !empty($link['url'])) {
                        $rawUrl = trim($link['url']);
                        if (str_starts_with($rawUrl, 'http://') || str_starts_with($rawUrl, 'https://')) {
                            $targetUrl = preg_replace('/\.php$/i', '', $rawUrl);
                        } else {
                            $cleanSlug = ltrim($rawUrl, '/');
                            $cleanSlug = preg_replace('/\.php$/i', '', $cleanSlug);
                            $targetUrl = service_url($cleanSlug);
                        }
                        $lines[] = '- [' . trim($link['anchor']) . '](' . $targetUrl . ')';
                    }
                }
                $lines[] = '';
            }

            $markdownDocument = implode("\n", $lines) . "\n";

            // Write primary slug-based Markdown file atomically; only touch numeric {id}.md if no slug or legacy file already exists
            $idPath = self::getFilePath($blogId);
            $primaryPath = !empty($blog['slug'])
                ? (self::getContentDir() . '/' . $blog['slug'] . '.md')
                : $idPath;

            if (!self::writeAtomicFile($primaryPath, $markdownDocument)) {
                return false;
            }

            if ($primaryPath !== $idPath && file_exists($idPath)) {
                self::writeAtomicFile($idPath, $markdownDocument);
            }

            // Update database markdown_content and match mtime so auto-sync stays consistent
            $mtime = (int) filemtime($primaryPath);
            $updStmt = $db->prepare("UPDATE blogs SET markdown_content = :md, updated_at = FROM_UNIXTIME(:mt) WHERE id = :id");
            $updStmt->execute(['md' => $markdownDocument, 'mt' => $mtime, 'id' => $blogId]);

            return true;
        } catch (Exception $e) {
            error_log('MarkdownGenerator Error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Regenerate Markdown files for all published blogs
     */
    public static function generateAll(): array {
        $results = ['success' => 0, 'failed' => 0, 'deleted' => 0];
        try {
            $db = Database::getInstance()->getConnection();
            $blogs = $db->query("SELECT id, status FROM blogs")->fetchAll(PDO::FETCH_ASSOC);

            foreach ($blogs as $b) {
                $bid = (int) $b['id'];
                if ($b['status'] === 'published') {
                    if (self::generate($bid)) {
                        $results['success']++;
                    } else {
                        $results['failed']++;
                    }
                } else {
                    self::delete($bid);
                    $results['deleted']++;
                }
            }
        } catch (Exception $e) {
            error_log('MarkdownGenerator::generateAll Error: ' . $e->getMessage());
        }
        return $results;
    }
}

