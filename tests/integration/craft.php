<?php

use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\web\Response;
use Noo\CraftSitemap\Module;
use Noo\CraftSitemap\SitemapGenerator;
use yii\base\Event;
use yii\caching\TagDependency;

$vendor = dirname(__DIR__, 2).'/vendor';
require $vendor.'/autoload.php';

if ($argv[1] === 'request') {
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['SERVER_PORT'] = 443;
    $_SERVER['HTTP_HOST'] = 'sitemap.example';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/shop/'.$argv[2];
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/shop/index.php';
    $_SERVER['SCRIPT_FILENAME'] = getenv('CRAFT_BASE_PATH').'/web/index.php';
    $app = require $vendor.'/craftcms/cms/bootstrap/web.php';
    if (($argv[3] ?? null) === 'headers') {
        $response = $app->getResponse();
        $response->on(Response::EVENT_AFTER_PREPARE, static function () use ($response) {
            $response->content = $response->statusCode.' '.$response->headers->get('Retry-After', 'none');
        });
    }
    if (($argv[3] ?? null) === 'overlap') {
        // Pause the real rebuild while two other requests contend for its lock.
        $results = [];
        Event::on(Entry::class, Entry::EVENT_SET_ROUTE, static function () use (&$results) {
            if ($results) {
                return;
            }
            foreach (['sitemap.xml', 'sitemap-default.xml'] as $path) {
                $results[$path] = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__)." request $path headers");
            }
        });
    }
    if (SitemapGenerator::fixedBaseUrl(new Site(['baseUrl' => '@web/de/'])) !== null ||
        SitemapGenerator::fixedBaseUrl(new Site(['baseUrl' => '$TEST_DYNAMIC_BASE'])) !== null) {
        throw new RuntimeException('Request-derived site origin was accepted.');
    }
    $status = $app->run();
    if (isset($results) && $results !== ['sitemap.xml' => '503 5', 'sitemap-default.xml' => '503 5']) {
        throw new RuntimeException('Expected 503 and Retry-After 5, got '.json_encode($results));
    }
    exit($status);
}

$app = require $vendor.'/craftcms/cms/bootstrap/console.php';
if ($argv[1] === 'rename') {
    $cache = $app->getCache();
    $dependency = new TagDependency(['tags' => Module::CACHE_TAG]);
    $dependency->evaluateDependency($cache);
    $entry = Entry::find()->slug('visible')->one();
    $tx = $app->getDb()->beginTransaction();
    $entry->slug = 'renamed';
    if (! $app->getElements()->saveElement($entry) || $dependency->isChanged($cache)) {
        throw new RuntimeException('Entry save failed or invalidated before commit.');
    }
    $tx->commit();
    if (! $dependency->isChanged($cache)) {
        throw new RuntimeException('Entry save did not invalidate on commit.');
    }
    exit;
}
if ($argv[1] === 'drafts') {
    $entries = $app->getEntries();
    $block = new EntryType(['name' => 'Block', 'handle' => 'block']);
    if (! $entries->saveEntryType($block)) {
        throw new RuntimeException(json_encode($block->getErrors()));
    }
    $field = new Matrix([
        'name' => 'Blocks', 'handle' => 'blocks', 'entryTypes' => [$block],
        'siteSettings' => [$app->getSites()->getPrimarySite()->uid => [
            'uriFormat' => '{owner.slug}/{slug}', 'template' => 'index',
        ]],
    ]);
    if (! $app->getFields()->saveField($field)) {
        throw new RuntimeException(json_encode($field->getErrors()));
    }
    $page = $entries->getEntryTypeByHandle('page');
    $page->getFieldLayout()->setTabs([['name' => 'Content', 'elements' => [new CustomField($field)]]]);
    if (! $entries->saveEntryType($page)) {
        throw new RuntimeException(json_encode($page->getErrors()));
    }

    $newPage = static fn (string $slug) => new Entry([
        'sectionId' => $entries->getSectionByHandle('visible')->id, 'typeId' => $page->id,
        'title' => $slug, 'slug' => $slug, 'authorId' => 1,
    ]);
    $addBlock = static function (Entry $owner, string $slug) use ($app, $field, $block) {
        $entry = new Entry([
            'owner' => $owner, 'fieldId' => $field->id, 'typeId' => $block->id,
            'title' => $slug, 'slug' => $slug,
        ]);
        if (! $app->getElements()->saveElement($entry)) {
            throw new RuntimeException(json_encode($entry->getErrors()));
        }
    };
    $live = $newPage('nestlive');
    if (! $app->getElements()->saveElement($live)) {
        throw new RuntimeException(json_encode($live->getErrors()));
    }
    $addBlock($live, 'nest');
    $draft = $app->getDrafts()->createDraft($live, 1, provisional: true);
    $addBlock($draft, 'unreleased');
    $unpublished = $newPage('nestdraft');
    if (! $app->getDrafts()->saveElementAsDraft($unpublished, 1)) {
        throw new RuntimeException(json_encode($unpublished->getErrors()));
    }
    $addBlock($unpublished, 'nest');
    exit;
}
if ($argv[1] === 'legacy-cache') {
    // An upgrade can leave a still-valid page generated before the owner check.
    $cache = $app->getCache();
    $siteId = $app->getSites()->getPrimarySite()->id;
    $dependency = new TagDependency(['tags' => Module::CACHE_TAG]);
    $dependency->evaluateDependency($cache);
    $xml = '<urlset><url><loc>https://sitemap.example/shop/nestlive/unreleased</loc></url></urlset>';
    $manifest = ['generation' => 'legacy', 'dependency' => $dependency, 'counts' => [$siteId => 1]];
    if (! $cache->set(['legacy', $siteId, 1], $xml) || ! $cache->set("craft-sitemap:v2:$siteId:0", $manifest)) {
        throw new RuntimeException('Could not cache the old sitemap.');
    }
    exit;
}
if ($argv[1] === 'publish') {
    $draft = Entry::find()->drafts()->provisionalDrafts(null)->slug($argv[2])->one();
    $app->getDrafts()->applyDraft($draft);
    exit;
}
if ($argv[1] !== 'seed') {
    exit($app->run());
}

$type = new EntryType(['name' => 'Page', 'handle' => 'page']);
$entries = $app->getEntries();
if (! $entries->saveEntryType($type)) {
    throw new RuntimeException(json_encode($type->getErrors()));
}
foreach (['visible' => '', 'hidden' => 'does-not-exist'] as $slug => $template) {
    $section = new Section([
        'name' => ucfirst($slug), 'handle' => $slug, 'type' => Section::TYPE_CHANNEL,
        'entryTypes' => [$type], 'siteSettings' => [new Section_SiteSettings([
            'siteId' => $app->getSites()->getPrimarySite()->id, 'hasUrls' => true,
            'uriFormat' => '{slug}', 'template' => $template,
        ])],
    ]);
    if (! $entries->saveSection($section)) {
        throw new RuntimeException(json_encode($section->getErrors()));
    }
    $entry = new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'title' => $slug, 'slug' => $slug, 'authorId' => 1]);
    if (! $app->getElements()->saveElement($entry)) {
        throw new RuntimeException(json_encode($entry->getErrors()));
    }
}
