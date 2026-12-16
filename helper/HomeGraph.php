<?php
namespace OmekaTheme\Helper;

use Laminas\View\Helper\AbstractHelper;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;

/**
 * Lean, purpose-built graph lookups for the home page only.
 *
 * The home page resolves many random items per request, so it uses these
 * bounded queries rather than SecondDegreeResources (which returns rendered
 * HTML). The traversal RULES are kept identical to SecondDegreeResources and
 * view/common/resource-page-block-layout/linked-resources.phtml — do not fork
 * them (see designs/home-page-plan.md section 2):
 *
 *   - Document / Photograph -> Event / Org / Person  via dcterms:relation (13)
 *   - Event -> Organization                          via dcterms:relation (13)
 *   - Event -> Person                                via ceramic:creator (501)
 *
 * Usage from a template:
 *   $graph    = $this->homeGraph();
 *   $pool     = $graph->imagePool(120);
 *   $tile     = $graph->discoverTile(HomeGraph::TPL_PERSON, $pool);
 *   $selected = $graph->orgDescendantPool(4211, 32);
 */
class HomeGraph extends AbstractHelper
{
    const TPL_DOCUMENT = 15;
    const TPL_EVENT = 16;
    const TPL_PERSON = 17;
    const TPL_ORGANIZATION = 18;
    const TPL_PHOTOGRAPH = 20;

    const PROP_RELATION = 13;   // dcterms:relation
    const PROP_CREATOR = 501;   // ceramic:creator

    /**
     * Bounds for orgDescendantPool(). Each reverse lookup is a single-target
     * query (one indexed `res` clause), so these cap the number of round trips.
     */
    const SAMPLE_ORGS = 8;
    const EVENTS_PER_ORG = 3;
    /** Total Events to draw on, shared out when the item set holds fewer than SAMPLE_ORGS orgs. */
    const EVENT_BUDGET = 24;
    const HYDRATE_CHUNK = 40;
    /** Hard cap on items hydrated while looking for thumbnails, so a media-poor branch cannot stall the page. */
    const CANDIDATE_CAP = 120;

    /** @var \Omeka\Api\Manager */
    protected $api;

    /** @var int|null */
    protected $siteId;

    /** @var float */
    protected $started;

    /** @var array Timing marks: [seconds, label, count|null]. Read via marks(). */
    protected $marks = [];

    public function __invoke()
    {
        $view = $this->getView();
        $this->api = $view->api();
        $this->siteId = isset($view->site) ? $view->site->id() : null;
        $this->started = microtime(true);
        return $this;
    }

    /**
     * Elapsed-time marks recorded so far, for the home page's ?hgdebug output.
     *
     * @return array[] Each: [seconds, label, count|null]
     */
    public function marks()
    {
        return $this->marks;
    }

    /**
     * Absolute time the marks are relative to, so PerfProbe can merge them into
     * a single request-relative timeline.
     *
     * @return float
     */
    public function startedAt()
    {
        return $this->started;
    }

    protected function mark($label, $count = null)
    {
        $this->marks[] = [round(microtime(true) - $this->started, 3), $label, $count];
    }

    /**
     * Live total of items for a resource template, scoped to the current site.
     *
     * @param int $templateId
     * @param array $extra Additional query params (e.g. ['has_media' => 1]).
     * @return int
     */
    public function typeCount($templateId, array $extra = [])
    {
        $query = $extra + ['resource_template_id' => $templateId, 'limit' => 0];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        return $this->api->search('items', $query)->getTotalResults();
    }

    /**
     * A shuffled pool of Documents and Photographs that carry media, taken from
     * a random window of the collection so the home page varies between loads.
     *
     * Only `has_media=1` is enforced here. Whether an item actually has a large
     * derivative is checked by discoverTile() on the candidate it picks: each
     * check costs an N+1 primaryMedia() lookup (~23ms) and only a handful of
     * pool entries are ever used, so checking all 60 up front cost ~1.3s for
     * nothing (optimization.md 2.1).
     *
     * @param int $limit Approximate pool size.
     * @return AbstractResourceEntityRepresentation[]
     */
    public function imagePool($limit = 120)
    {
        $perTemplate = (int) ceil($limit / 2);
        $items = array_merge(
            $this->randomWindow(self::TPL_DOCUMENT, $perTemplate),
            $this->randomWindow(self::TPL_PHOTOGRAPH, $perTemplate)
        );
        shuffle($items);
        $this->mark('imagePool: windows read', count($items));
        return $items;
    }

    /**
     * Pick a Discover tile (typed resource + image) by walking up from the
     * pool, guaranteeing the tile always has an image: a candidate is only
     * accepted once its large derivative has been resolved, and a candidate
     * without one is skipped like any other miss.
     *
     * The thumbnail check comes after the type walk on purpose. It is the
     * expensive lookup (one primaryMedia() query per call), while the walk
     * rejects far more candidates than a missing derivative does, so this
     * order keeps the checks down to roughly one per tile.
     *
     * @param int $templateId One of TPL_DOCUMENT/EVENT/PERSON/ORGANIZATION.
     * @param AbstractResourceEntityRepresentation[] $pool From imagePool().
     * @param array $usedItemIds Pool item ids already consumed by other tiles.
     * @return array|null ['resource' => rep, 'imageUrl' => string, 'sourceId' => int]
     */
    public function discoverTile($templateId, array $pool, array $usedItemIds = [])
    {
        $checked = 0;
        foreach ($pool as $item) {
            if (in_array($item->id(), $usedItemIds, true)) {
                continue;
            }
            $typed = $this->walkToType($item, $templateId);
            if (!$typed) {
                continue;
            }
            $checked++;
            $imageUrl = $item->thumbnailDisplayUrl('large');
            if ($imageUrl === null) {
                continue;
            }
            $this->mark("discoverTile $templateId: matched", "$checked thumbnails checked");
            return [
                'resource' => $typed,
                'imageUrl' => $imageUrl,
                'sourceId' => $item->id(),
            ];
        }
        $this->mark("discoverTile $templateId: no match", "$checked thumbnails checked");
        return null;
    }

    /**
     * From an image-bearing Document/Photograph, resolve the typed resource for
     * a Discover category, or null if the chain does not reach that type.
     */
    protected function walkToType(AbstractResourceEntityRepresentation $item, $templateId)
    {
        switch ($templateId) {
            case self::TPL_DOCUMENT:
                return $this->templateId($item) === self::TPL_DOCUMENT ? $item : null;
            case self::TPL_EVENT:
                return $this->relatedByTemplate($item, self::TPL_EVENT);
            case self::TPL_ORGANIZATION:
                // Document may relate directly to an Org, else via its Event.
                $org = $this->relatedByTemplate($item, self::TPL_ORGANIZATION);
                if ($org) {
                    return $org;
                }
                $event = $this->relatedByTemplate($item, self::TPL_EVENT);
                return $event ? $this->relatedByTemplate($event, self::TPL_ORGANIZATION) : null;
            case self::TPL_PERSON:
                $event = $this->relatedByTemplate($item, self::TPL_EVENT);
                return $event ? $this->firstResourceValue($event, 'ceramic:creator', self::TPL_PERSON) : null;
        }
        return null;
    }

    /**
     * Documents and Photographs connected to the Organizations in an item set,
     * for the home page's "Selected items" grid. Two routes per Organization:
     *
     *   1. Direct: media that credit the Org themselves, through any of
     *      ItemRelations::DIRECT_DOC_PROPS (the Organization page's own "מדיה"
     *      rule), Documents and Photographs alike.
     *   2. Through Events: the Org's Events, found as ItemRelations::events()
     *      finds them (dcterms:relation 13 OR any of ROLE_PROPS), then the
     *      media that reference a sampled Event through dcterms:relation (13).
     *
     * Every lookup is a reverse (subject) lookup on ONE property and ONE target,
     * the same query shape as ItemRelations::subjects(). Batching lookups into
     * an OR'd query was tried and reverted: see optimization.md 2.3. Many cheap
     * single-target lookups beat one OR'd join here, so do not "optimize" this
     * back without measuring the fragment first. The cost is about one lookup
     * per (property, template) for each sampled Org, plus two per sampled Event.
     *
     * At most half of an Org's bucket comes from route 1, so an Org with many
     * publications of its own still shows media from its Events.
     *
     * No Event is visited twice: an Event reached through both 13 and a role
     * property counts once for its Org, and an Event shared by two sampled
     * Orgs (one hosts, the other supports, say) is left to the Org that
     * reached it first. A Document or Photograph reached by several routes is
     * likewise kept once.
     *
     * Results are collected into one bucket per Organization and then
     * interleaved round-robin, so the first screenful shows as many different
     * Organizations as possible.
     *
     * An item with no large thumbnail of its own gets its template's
     * ResourcePlaceholder image (isPlaceholder = true).
     *
     * @param int $itemSetId Item set holding the Organizations.
     * @param int $limit Number of items wanted.
     * @return array[] Each: ['item' => rep, 'imageUrl' => string, 'isPlaceholder' => bool]
     */
    public function orgDescendantPool($itemSetId, $limit = 32)
    {
        $orgIds = $this->sample($this->orgIdsInSet($itemSetId), self::SAMPLE_ORGS);
        $this->mark('orgs sampled', count($orgIds));
        if (!$orgIds) {
            return [];
        }

        // Via plugin(): the helper's class file is only loaded by its factory.
        $relations = $this->getView()->plugin('ItemRelations');
        $directProps = $relations::DIRECT_DOC_PROPS;
        $eventProps = array_merge([$relations::PROP_RELATION], $relations::ROLE_PROPS);
        $mediaTemplates = [self::TPL_DOCUMENT, self::TPL_PHOTOGRAPH];

        // Oversample per org so a bucket can still fill the round-robin after
        // duplicates and unusable items drop out.
        $perOrg = (int) ceil($limit / count($orgIds)) * 2;
        $directMax = (int) ceil($perOrg / 2);
        $eventsPerOrg = max(self::EVENTS_PER_ORG, (int) ceil(self::EVENT_BUDGET / count($orgIds)));

        $buckets = [];
        $queried = 0;
        $seenEvents = [];
        foreach ($orgIds as $orgId) {
            // 1. Media that credit the Organization directly.
            $direct = [];
            foreach ($mediaTemplates as $tpl) {
                foreach ($directProps as $pid) {
                    foreach ($this->subjectIdsFor($orgId, $tpl, $pid) as $id) {
                        $direct[$id] = true;
                    }
                    $queried++;
                }
            }
            $ids = array_fill_keys($this->sample(array_keys($direct), $directMax), true);

            // 2. Media of the Organization's Events. Keyed by id, so an Event
            // linked through more than one property counts once; Events an
            // earlier Org already reached are skipped.
            $eventIds = [];
            foreach ($eventProps as $pid) {
                foreach ($this->subjectIdsFor($orgId, self::TPL_EVENT, $pid) as $id) {
                    if (!isset($seenEvents[$id])) {
                        $eventIds[$id] = true;
                    }
                }
                $queried++;
            }
            foreach ($this->sample(array_keys($eventIds), $eventsPerOrg) as $eventId) {
                if (count($ids) >= $perOrg) {
                    break;
                }
                $seenEvents[$eventId] = true;
                foreach ($mediaTemplates as $tpl) {
                    foreach ($this->subjectIdsFor($eventId, $tpl, self::PROP_RELATION) as $id) {
                        $ids[$id] = true;
                    }
                    $queried++;
                }
            }

            if ($ids) {
                $buckets[] = $this->sample(array_keys($ids), $perOrg);
            }
        }
        $this->mark('orgs with items (queries)', count($buckets) . '/' . $queried);
        if (!$buckets) {
            return [];
        }

        $ordered = array_slice($this->roundRobin($buckets), 0, self::CANDIDATE_CAP);
        $this->mark('candidates interleaved', count($ordered));

        $selected = $this->hydrateInOrder($ordered, $limit, true);
        $this->mark('selected items hydrated', count($selected));
        return $selected;
    }

    // ---- low-level helpers -------------------------------------------------

    /** Ids of the Organizations in an item set, scoped to the current site. */
    protected function orgIdsInSet($itemSetId)
    {
        $query = [
            'item_set_id' => $itemSetId,
            'resource_template_id' => self::TPL_ORGANIZATION,
        ];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        return $this->scalarIds($query);
    }

    /**
     * Ids of items of a template that reference one target through one property.
     * Single-target so the values-table index is usable — same query shape as
     * ItemRelations::subjects().
     *
     * @param array $extra Additional query params (e.g. ['has_media' => 1]).
     * @return int[]
     */
    protected function subjectIdsFor($targetId, $templateId, $propertyId, array $extra = [])
    {
        $query = $extra + ['resource_template_id' => $templateId];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        $query['property'][] = [
            'property' => $propertyId,
            'type' => 'res',
            'text' => $targetId,
        ];
        return $this->scalarIds($query);
    }

    /**
     * Interleave buckets one entry at a time (bucket order shuffled per call),
     * so consecutive positions come from different buckets. Ids appearing in
     * more than one bucket keep their earliest position.
     *
     * @param array[] $buckets
     * @return int[]
     */
    protected function roundRobin(array $buckets)
    {
        shuffle($buckets);
        $out = [];
        for ($i = 0, $added = true; $added; $i++) {
            $added = false;
            foreach ($buckets as $bucket) {
                if (isset($bucket[$i])) {
                    $out[] = $bucket[$i];
                    $added = true;
                }
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Read items by id and return the first $limit of them, in the order of
     * $ids, that have a large thumbnail.
     *
     * Hydration is lazy per chunk: the next chunk is read only if the previous
     * ones have not yet produced $limit items, so the usual case is one chunk
     * of HYDRATE_CHUNK rather than all CANDIDATE_CAP ids (optimization.md 2.2).
     * Chunks follow $ids order and are consumed in order, so the result order
     * is the same as hydrating everything up front.
     *
     * Each entry carries the URL found during the check, because
     * thumbnailDisplayUrl() is not memoized on the representation: calling it
     * again in the view would repeat the primaryMedia() query per item.
     *
     * With $usePlaceholder, an item without a large thumbnail takes its
     * template's ResourcePlaceholder image instead of being skipped.
     *
     * @return array[] Each: ['item' => rep, 'imageUrl' => string, 'isPlaceholder' => bool]
     */
    protected function hydrateInOrder(array $ids, $limit, $usePlaceholder = false)
    {
        $tiles = [];
        foreach (array_chunk($ids, self::HYDRATE_CHUNK) as $chunk) {
            $query = ['id' => $chunk];
            if ($this->siteId) {
                $query['site_id'] = $this->siteId;
            }
            $byId = [];
            foreach ($this->api->search('items', $query)->getContent() as $item) {
                $byId[$item->id()] = $item;
            }
            foreach ($chunk as $id) {
                if (!isset($byId[$id])) {
                    continue;
                }
                $imageUrl = $byId[$id]->thumbnailDisplayUrl('large');
                $isPlaceholder = false;
                if ($imageUrl === null && $usePlaceholder) {
                    $imageUrl = $this->getView()->ResourcePlaceholder($byId[$id]);
                    $isPlaceholder = true;
                }
                if ($imageUrl === null) {
                    continue;
                }
                $tiles[] = ['item' => $byId[$id], 'imageUrl' => $imageUrl, 'isPlaceholder' => $isPlaceholder];
                if (count($tiles) >= $limit) {
                    return $tiles;
                }
            }
        }
        return $tiles;
    }

    /** Random subset of at most $max ids. */
    protected function sample(array $ids, $max)
    {
        shuffle($ids);
        return array_slice($ids, 0, $max);
    }

    /**
     * Run an id-only (scalar) item search and return a flat list of ids.
     *
     * @return int[]
     */
    protected function scalarIds(array $query)
    {
        $query['return_scalar'] = 'id';
        return array_values(array_map('intval', $this->api->search('items', $query)->getContent()));
    }

    /**
     * A window of items for a template starting at a random offset.
     *
     * @return AbstractResourceEntityRepresentation[]
     */
    protected function randomWindow($templateId, $limit)
    {
        $extra = ['has_media' => 1];
        $count = $this->typeCount($templateId, $extra);
        if ($count === 0) {
            return [];
        }
        $offset = $count > $limit ? random_int(0, $count - $limit) : 0;
        $query = $extra + [
            'resource_template_id' => $templateId,
            'limit' => $limit,
            'offset' => $offset,
        ];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        return $this->api->search('items', $query)->getContent();
    }

    protected function templateId(AbstractResourceEntityRepresentation $resource)
    {
        $template = $resource->resourceTemplate();
        return $template ? $template->id() : null;
    }

    /**
     * All resources linked from $resource via dcterms:relation (13).
     *
     * @return AbstractResourceEntityRepresentation[]
     */
    protected function relationTargets(AbstractResourceEntityRepresentation $resource)
    {
        $targets = [];
        foreach ((array) $resource->value('dcterms:relation', ['all' => true]) as $value) {
            $linked = $value->valueResource();
            if ($linked) {
                $targets[] = $linked;
            }
        }
        return $targets;
    }

    /**
     * First dcterms:relation target whose template matches, or null.
     */
    protected function relatedByTemplate(AbstractResourceEntityRepresentation $resource, $templateId)
    {
        foreach ($this->relationTargets($resource) as $target) {
            if ($this->templateId($target) === $templateId) {
                return $target;
            }
        }
        return null;
    }

    /**
     * First value-resource of $term whose template matches, or null.
     */
    protected function firstResourceValue(AbstractResourceEntityRepresentation $resource, $term, $templateId)
    {
        foreach ((array) $resource->value($term, ['all' => true]) as $value) {
            $linked = $value->valueResource();
            if ($linked && $this->templateId($linked) === $templateId) {
                return $linked;
            }
        }
        return null;
    }
}
