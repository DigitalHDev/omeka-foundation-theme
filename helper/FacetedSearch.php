<?php
namespace OmekaTheme\Helper;

use Laminas\View\Helper\AbstractHelper;

/**
 * Faceted search / results page for the ceramics archive.
 *
 * Backs the unified results page (designs/search.html) reached from the header
 * search-bar, the slide-in search panel, and the hamburger item-type links. It
 * searches item TITLES with "contains" and narrows by three columns: item type,
 * decade and domain.
 *
 * Domains (cidoc:P19i_was_made_for) live on Events, so for Documents they are
 * applied through the data graph (Document -> its Event -> the Event's domain).
 * The traversal RULES are
 * kept identical to ItemRelations / SecondDegreeResources and MUST NOT be forked
 * (see the SecondDegreeResources policy in CLAUDE.md):
 *
 *   - Document -> Event : Document references the Event via dcterms:relation (13)
 *   - Event    -> Person: Event references the Person via a creator-role prop
 *                         (ItemRelations::ROLE_PROPS)
 *   - Event    -> Org   : Event references the Org via dcterms:relation (13)
 *
 * The columns combine as: across columns = AND, within a column = OR. OR
 * groups are resolved as separate id-only (scalar) queries and combined with PHP
 * set operations, so only the visible page is ever hydrated (plus, for the
 * People/Org decade counts, the dated Events - see resourcesConnectedToEvents()).
 *
 * Facet counts: each decade / domain entry carries the number of results the
 * search would return with that entry as the column's only selection and every
 * OTHER column as it is (so a column's own selections never change its counts).
 * Unticked entries with a count of 0 are hidden; ticked ones always show.
 * Domain counts cover Events and Documents only, because the domain filter does
 * not apply to People/Orgs.
 *
 * The decade and domain columns each carry a "none" entry (value self::NONE):
 *
 *   - decades[]=none : Events/Documents with no dcterms:date of their own;
 *                      People/Orgs credited by no dated Event (including those
 *                      with no Event at all).
 *   - domains[]=none : Events with no domain value; Documents none of whose
 *                      related Events has a domain (including Documents related
 *                      to no Event). People/Orgs are not domain-filtered.
 */
class FacetedSearch extends AbstractHelper
{
    const TPL_DOCUMENT = 15;
    const TPL_EVENT = 16;
    const TPL_PERSON = 17;
    const TPL_ORGANIZATION = 18;
    const TPL_PHOTOGRAPH = 20;

    const PROP_TITLE = 'dcterms:title';
    const PROP_DATE = 'dcterms:date';
    const PROP_RELATION = 'dcterms:relation';
    const PROP_DOMAIN = 'cidoc:P19i_was_made_for';

    /**
     * Creator-role properties connecting an Event to an Agent (Person or
     * Organization). Exact mirror of ItemRelations::ROLE_PROPS - keep in sync.
     */
    const ROLE_PROPS = [501, 502, 512, 518, 511, 514, 503, 500, 506, 504];

    /** dcterms:type value marking the Event subtype that carries a domain. */
    const EVENT_TYPE_WITH_DOMAIN = 'אירוע';

    /** Param value of the "no date" / "no domain" entries in decades[] and domains[]. */
    const NONE = 'none';

    /** Event ids per Document-by-relation query (see documentsRelatedToEvents()). */
    const RELATION_BATCH = 50;

    /** Labels of the NONE entries in the decade and domain columns. */
    const LABEL_UNDATED = 'ללא תאריך';
    const LABEL_NO_DOMAIN = 'ללא תחום';

    /**
     * The selectable item types, in right-to-left display order (per design):
     * People, Events, Documents, Organizations.
     */
    const TYPES = [
        self::TPL_PERSON => 'אנשים',
        self::TPL_EVENT => 'אירועים',
        self::TPL_DOCUMENT => 'מדיה',
        self::TPL_ORGANIZATION => 'ארגונים',
    ];

    /** @var \Omeka\Api\Manager */
    protected $api;

    /** @var int|null */
    protected $siteId;

    // Parsed request state.
    protected $q = '';
    protected $types = [];
    protected $decades = [];
    protected $undated = false;
    protected $domains = [];
    protected $noDomain = false;
    protected $page = 1;
    protected $perPage = 24;

    /** @var array|null Memoized full result id list. */
    protected $resultIds = null;

    /** @var array Memoized Event id lists, keyed by query. */
    protected $eventCache = [];

    /** @var array Memoized scalarIds() results, keyed by serialized query. */
    protected $scalarCache = [];

    /**
     * @var array Memoized Event -> linked resource ids, per Event id:
     *   [eventId => ['person' => int[], 'org' => int[]]]
     */
    protected $eventLinks = [];

    /** @var array|null Memoized facet entry lists. */
    protected $decadeFacetList = null;
    protected $domainFacetList = null;

    public function __invoke()
    {
        $view = $this->getView();
        $this->api = $view->api();
        $this->siteId = isset($view->site) ? $view->site->id() : null;
        $this->perPage = (int) $view->siteSetting('pagination_per_page', 24) ?: 24;
        $this->parseParams();
        return $this;
    }

    // ---- request parsing ---------------------------------------------------

    protected function parseParams(): void
    {
        $query = $this->getView()->params()->fromQuery();

        // Title term: prefer "q"; fall back to the core property-title scheme the
        // header used previously (property[0][text]).
        $this->q = trim((string) ($query['q'] ?? $this->legacyTitleTerm($query)));

        // Item types: prefer "types[]"; fall back to "resource_template_id".
        $rawTypes = $query['types'] ?? $query['resource_template_id'] ?? [];
        $this->types = $this->intList($rawTypes, array_keys(self::TYPES));

        $rawDecades = $this->stringList($query['decades'] ?? []);
        $this->undated = in_array(self::NONE, $rawDecades, true);
        $this->decades = array_values(array_filter(array_map('intval', $rawDecades)));

        $domains = $this->stringList($query['domains'] ?? []);
        $this->noDomain = in_array(self::NONE, $domains, true);
        $this->domains = array_values(array_diff($domains, [self::NONE]));

        $this->page = max(1, (int) ($query['page'] ?? 1));
    }

    protected function legacyTitleTerm(array $query): string
    {
        if (!empty($query['property'][0]['text']) && (string) ($query['property'][0]['property'] ?? '') === '1') {
            return (string) $query['property'][0]['text'];
        }
        return '';
    }

    /** Whitelist a list of ints against allowed values; empty input => all allowed. */
    protected function intList($raw, array $allowed): array
    {
        $ids = array_map('intval', (array) $raw);
        $ids = array_values(array_intersect($ids, $allowed));
        return $ids ?: $allowed;
    }

    protected function stringList($raw): array
    {
        $out = [];
        foreach ((array) $raw as $v) {
            $v = trim((string) $v);
            if ($v !== '') {
                $out[] = $v;
            }
        }
        return array_values(array_unique($out));
    }

    // ---- public accessors used by the template -----------------------------

    public function term(): string
    {
        return $this->q;
    }

    public function selectedTypes(): array
    {
        return $this->types;
    }

    /** Selected decade starts (ints), plus self::NONE when "undated" is ticked. */
    public function selectedDecades(): array
    {
        return $this->undated ? array_merge($this->decades, [self::NONE]) : $this->decades;
    }

    /** Selected domain values, plus self::NONE when "no domain" is ticked. */
    public function selectedDomains(): array
    {
        return $this->noDomain ? array_merge($this->domains, [self::NONE]) : $this->domains;
    }

    /** True when the domain column is active (Events and/or Documents selected). */
    public function domainColumnsEnabled(): bool
    {
        return in_array(self::TPL_EVENT, $this->types, true)
            || in_array(self::TPL_DOCUMENT, $this->types, true);
    }

    public function totalCount(): int
    {
        return count($this->computeResultIds());
    }

    public function page(): int
    {
        return $this->page;
    }

    public function perPage(): int
    {
        return $this->perPage;
    }

    public function totalPages(): int
    {
        return (int) ceil($this->totalCount() / $this->perPage) ?: 1;
    }

    /**
     * Hydrated resources for the current page, sorted by dcterms:date ascending.
     *
     * @return \Omeka\Api\Representation\ItemRepresentation[]
     */
    public function pageResults(): array
    {
        $ids = $this->computeResultIds();
        if (!$ids) {
            return [];
        }
        $query = [
            'id' => $ids,
            'sort_by' => 'dcterms:date',
            'sort_order' => 'asc',
            'page' => $this->page,
            'per_page' => $this->perPage,
        ];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        return $this->api->search('items', $query)->getContent();
    }

    // ---- result id resolution (resolve-then-union) -------------------------

    protected function computeResultIds(): array
    {
        if ($this->resultIds === null) {
            $this->resultIds = $this->resolveIds();
        }
        return $this->resultIds;
    }

    /**
     * Resolve the result ids from the current filter state. Not memoized: the
     * facet counts call it (through resolveWith()) with the state swapped.
     */
    protected function resolveIds(): array
    {
        $eventConstraintActive = $this->domainColumnsEnabled()
            && (!empty($this->domains) || $this->noDomain);

        // E: events matching the selected domain(s).
        $eventSet = $eventConstraintActive ? $this->eventsMatchingDomain() : null;
        // Events whose own date falls in the selected decade(s) (for People/Org derivation).
        $eventsInDecade = $this->decades ? $this->eventsInDecades($this->decades) : null;

        $all = [];
        foreach ($this->types as $tpl) {
            foreach ($this->idsForType($tpl, $eventSet, $eventsInDecade, $eventConstraintActive) as $id) {
                $all[$id] = true;
            }
        }
        return array_keys($all);
    }

    /**
     * resolveIds() with some filter properties temporarily overridden, e.g.
     * ['decades' => [1990], 'undated' => false]. The state is restored after.
     */
    protected function resolveWith(array $overrides): array
    {
        $saved = [];
        foreach ($overrides as $prop => $value) {
            $saved[$prop] = $this->$prop;
            $this->$prop = $value;
        }
        try {
            return $this->resolveIds();
        } finally {
            foreach ($saved as $prop => $value) {
                $this->$prop = $value;
            }
        }
    }

    protected function idsForType(int $tpl, ?array $eventSet, ?array $eventsInDecade, bool $eventConstraintActive): array
    {
        switch ($tpl) {
            case self::TPL_EVENT:
                // Own title + own decade, then intersect with the domain set.
                $base = $this->ownBase($tpl);
                if ($eventConstraintActive) {
                    $base = array_values(array_intersect($base, $eventSet ?? []));
                }
                return $base;

            case self::TPL_DOCUMENT:
                // Own title + own decade, then narrow through the related events.
                $base = $this->ownBase($tpl);
                if ($eventConstraintActive) {
                    $base = array_values(array_intersect($base, $this->documentsMatchingEventFilters($base)));
                }
                return $base;

            case self::TPL_PERSON:
            case self::TPL_ORGANIZATION:
                // Title only; decade is derived from connected events. No domain.
                $base = $this->scalarIds($this->typeQuery($tpl));
                if (!$this->decades && !$this->undated) {
                    return $base;
                }
                $matched = [];
                if ($eventsInDecade !== null) {
                    $matched = $this->resourcesConnectedToEvents($tpl, $eventsInDecade);
                }
                if ($this->undated) {
                    // Credited by no dated Event (or by no Event at all).
                    $dated = $this->resourcesConnectedToEvents($tpl, $this->eventsWhere(self::PROP_DATE, 'ex'));
                    $matched = array_merge($matched, array_diff($base, $dated));
                }
                return array_values(array_intersect($base, $matched));
        }
        return [];
    }

    /**
     * Items of a template matching the title term and (if any) the selected
     * decades on their OWN dcterms:date. Decades are OR'd via per-decade queries;
     * "undated" adds the items with no dcterms:date.
     */
    protected function ownBase(int $tpl): array
    {
        if (empty($this->decades) && !$this->undated) {
            return $this->scalarIds($this->typeQuery($tpl));
        }
        $queries = [];
        foreach ($this->decades as $start) {
            $query = $this->typeQuery($tpl);
            $query['property'][] = ['property' => self::PROP_DATE, 'type' => 'yrgte', 'text' => $start];
            $query['property'][] = ['property' => self::PROP_DATE, 'type' => 'yrlte', 'text' => $start + 9];
            $queries[] = $query;
        }
        if ($this->undated) {
            $query = $this->typeQuery($tpl);
            $query['property'][] = ['property' => self::PROP_DATE, 'type' => 'nex'];
            $queries[] = $query;
        }
        $ids = [];
        foreach ($queries as $query) {
            foreach ($this->scalarIds($query) as $id) {
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    /** Base query for a template: site scope + title-contains. */
    protected function typeQuery(int $tpl): array
    {
        $query = ['resource_template_id' => $tpl];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        if ($this->q !== '') {
            $query['property'][] = ['property' => self::PROP_TITLE, 'type' => 'in', 'text' => $this->q];
        }
        return $query;
    }

    /**
     * Events (template 16) matching the selected domain(s), plus the Events with
     * no domain when "no domain" is ticked. Each value is resolved as its own
     * scalar query and the results unioned.
     */
    protected function eventsMatchingDomain(): array
    {
        $set = $this->domains ? $this->eventsByPropertyValues(self::PROP_DOMAIN, $this->domains) : [];
        if ($this->noDomain) {
            $set = array_values(array_unique(array_merge($set, $this->eventsWhere(self::PROP_DOMAIN, 'nex'))));
        }
        return $set;
    }

    /**
     * Documents (among $base) that pass the domain filter through their related
     * Events. A Document passes "no domain" when none of its related Events has
     * a domain, so it is NOT enough for one of its Events to lack a domain: the
     * no-domain Events are kept out of the related-events lookup and the
     * Documents are found by subtraction instead.
     */
    protected function documentsMatchingEventFilters(array $base): array
    {
        $ids = [];
        if ($this->domains) {
            $ids = $this->documentsRelatedToEvents(
                $this->eventsByPropertyValues(self::PROP_DOMAIN, $this->domains)
            );
        }
        if ($this->noDomain) {
            $withDomain = $this->documentsRelatedToEvents($this->eventsWhere(self::PROP_DOMAIN, 'ex'));
            $ids = array_merge($ids, array_diff($base, $withDomain));
        }
        return array_values(array_unique($ids));
    }

    /** Event ids where $prop has any value ('ex') or no value ('nex'). Memoized. */
    protected function eventsWhere(string $prop, string $type): array
    {
        $key = "$type:$prop";
        if (!isset($this->eventCache[$key])) {
            $query = ['resource_template_id' => self::TPL_EVENT];
            if ($this->siteId) {
                $query['site_id'] = $this->siteId;
            }
            $query['property'][] = ['property' => $prop, 'type' => $type];
            $this->eventCache[$key] = $this->scalarIds($query);
        }
        return $this->eventCache[$key];
    }

    /** Union of Event ids whose $prop exactly equals any of $values. Memoized. */
    protected function eventsByPropertyValues(string $prop, array $values): array
    {
        $key = 'eq:' . $prop . ':' . implode("\x1f", $values);
        if (isset($this->eventCache[$key])) {
            return $this->eventCache[$key];
        }
        $ids = [];
        foreach ($values as $value) {
            $query = ['resource_template_id' => self::TPL_EVENT];
            if ($this->siteId) {
                $query['site_id'] = $this->siteId;
            }
            $query['property'][] = ['property' => $prop, 'type' => 'eq', 'text' => $value];
            foreach ($this->scalarIds($query) as $id) {
                $ids[$id] = true;
            }
        }
        return $this->eventCache[$key] = array_keys($ids);
    }

    /** Union of Event ids whose own dcterms:date falls in any selected decade. */
    protected function eventsInDecades(array $decades): array
    {
        $ids = [];
        foreach ($decades as $start) {
            $query = ['resource_template_id' => self::TPL_EVENT];
            if ($this->siteId) {
                $query['site_id'] = $this->siteId;
            }
            $query['property'][] = ['property' => self::PROP_DATE, 'type' => 'yrgte', 'text' => $start];
            $query['property'][] = ['property' => self::PROP_DATE, 'type' => 'yrlte', 'text' => $start + 9];
            foreach ($this->scalarIds($query) as $id) {
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Documents (15) that reference any event in $eventIds via dcterms:relation.
     *
     * One property clause per Event costs one table join per Event, and MariaDB
     * refuses more than 61 ("Too many tables"), which a domain with many Events
     * reaches. So the ids go in batches of RELATION_BATCH, each as one clause
     * with an id list (AdvancedSearch's array form of "res": a single join).
     */
    protected function documentsRelatedToEvents(array $eventIds): array
    {
        if (!$eventIds) {
            return [];
        }
        $ids = [];
        foreach (array_chunk(array_values($eventIds), self::RELATION_BATCH) as $batch) {
            $query = ['resource_template_id' => self::TPL_DOCUMENT];
            if ($this->siteId) {
                $query['site_id'] = $this->siteId;
            }
            $query['property'][] = ['property' => self::PROP_RELATION, 'type' => 'res', 'text' => $batch];
            foreach ($this->scalarIds($query) as $id) {
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * People (17) or Organizations (18) that the given events reference. Events
     * point at People through creator-role props and at Orgs through
     * dcterms:relation, so the events are read and their value-resources of the
     * requested template collected.
     *
     * Each Event is read at most once per request (see loadEventLinks()): the
     * People/Org decade counts ask for every dated Event across their calls.
     */
    protected function resourcesConnectedToEvents(int $tpl, array $eventIds): array
    {
        if (!$eventIds) {
            return [];
        }
        $this->loadEventLinks($eventIds);
        $key = $tpl === self::TPL_PERSON ? 'person' : 'org';
        $ids = [];
        foreach ($eventIds as $eventId) {
            foreach ($this->eventLinks[$eventId][$key] ?? [] as $id) {
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Read the Events not yet in $this->eventLinks (one search) and record, per
     * Event, the People it references through a role property and the Orgs it
     * references through dcterms:relation.
     */
    protected function loadEventLinks(array $eventIds): void
    {
        $missing = array_values(array_diff($eventIds, array_keys($this->eventLinks)));
        if (!$missing) {
            return;
        }
        $query = ['id' => $missing];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        $events = $this->api->search('items', $query)->getContent();

        $rolePropIds = array_flip(self::ROLE_PROPS);
        foreach ($missing as $eventId) {
            // Ids the search did not return (outside the site) link to nothing.
            $this->eventLinks[$eventId] = ['person' => [], 'org' => []];
        }
        foreach ($events as $event) {
            $links = ['person' => [], 'org' => []];
            foreach ($event->values() as $term => $propertyData) {
                $propertyId = $propertyData['property']->id();
                $isRole = isset($rolePropIds[$propertyId]);
                $isRelation = $term === self::PROP_RELATION;
                if (!$isRole && !$isRelation) {
                    continue;
                }
                foreach ($propertyData['values'] as $value) {
                    $linked = $value->valueResource();
                    $template = $linked ? $linked->resourceTemplate() : null;
                    if (!$template) {
                        continue;
                    }
                    if ($isRole && $template->id() == self::TPL_PERSON) {
                        $links['person'][$linked->id()] = $linked->id();
                    }
                    if ($isRelation && $template->id() == self::TPL_ORGANIZATION) {
                        $links['org'][$linked->id()] = $linked->id();
                    }
                }
            }
            $this->eventLinks[$event->id()] = [
                'person' => array_values($links['person']),
                'org' => array_values($links['org']),
            ];
        }
    }

    /**
     * Run an id-only (scalar) item search and return a flat list of ids.
     * Memoized per query: the facet counts re-run the same queries many times.
     *
     * @return int[]
     */
    protected function scalarIds(array $query): array
    {
        $query['return_scalar'] = 'id';
        $key = serialize($query);
        if (!isset($this->scalarCache[$key])) {
            $content = $this->api->search('items', $query)->getContent();
            $this->scalarCache[$key] = array_values(array_map('intval', $content));
        }
        return $this->scalarCache[$key];
    }

    // ---- facet value lists (via the Reference module) ----------------------

    /** Item-type checkboxes: [['id' => int, 'label' => string], ...] in design order. */
    public function typeFacets(): array
    {
        $facets = [];
        foreach (self::TYPES as $id => $label) {
            $facets[] = ['id' => $id, 'label' => $label];
        }
        return $facets;
    }

    /**
     * Decade checkboxes, newest first, then the "undated" entry:
     * [['value' => 1990|'none', 'label' => '1990-2000', 'count' => int,
     *   'selected' => bool], ...].
     *
     * Candidates are the decades of the Event and Document dates (Photographs
     * are left out because the search never returns them). Each count is the
     * result total with that decade as the only decade selected and the other
     * columns unchanged; unticked entries with a count of 0 are dropped.
     */
    public function decadeFacets(): array
    {
        if ($this->decadeFacetList !== null) {
            return $this->decadeFacetList;
        }
        $years = $this->referenceValues(
            self::PROP_DATE,
            [self::TPL_EVENT, self::TPL_DOCUMENT],
            true
        );
        $decades = [];
        foreach ($years as $year) {
            if (preg_match('/(\d{4})/', (string) $year, $m)) {
                $start = ((int) floor((int) $m[1] / 10)) * 10;
                $decades[$start] = true;
            }
        }
        $starts = array_keys($decades);
        rsort($starts);

        // People/Orgs get their decade from Events: read every dated Event in
        // one search up front instead of one search per decade.
        if (array_intersect([self::TPL_PERSON, self::TPL_ORGANIZATION], $this->types)) {
            $this->loadEventLinks($this->eventsWhere(self::PROP_DATE, 'ex'));
        }

        $entries = [];
        foreach ($starts as $start) {
            $entries[] = $this->facetEntry(
                $start,
                $start . '-' . ($start + 10),
                count($this->resolveWith(['decades' => [$start], 'undated' => false])),
                in_array($start, $this->decades, true)
            );
        }
        $entries[] = $this->facetEntry(
            self::NONE,
            self::LABEL_UNDATED,
            count($this->resolveWith(['decades' => [], 'undated' => true])),
            $this->undated
        );
        return $this->decadeFacetList = array_values(array_filter($entries));
    }

    /**
     * Domain checkboxes (custom vocab #9 values present on Events), then the
     * "no domain" entry, in the same shape as decadeFacets().
     *
     * Counts cover Events and Documents only: the domain filter does not apply
     * to People/Orgs, so counting them would add the same number to every
     * entry. When neither Events nor Documents are selected (the column is
     * disabled until one is ticked), both are counted.
     */
    public function domainFacets(): array
    {
        if ($this->domainFacetList !== null) {
            return $this->domainFacetList;
        }
        $types = array_values(array_intersect($this->types, [self::TPL_EVENT, self::TPL_DOCUMENT]))
            ?: [self::TPL_EVENT, self::TPL_DOCUMENT];

        $entries = [];
        foreach ($this->referenceValues(self::PROP_DOMAIN, [self::TPL_EVENT]) as $domain) {
            $domain = (string) $domain;
            $entries[] = $this->facetEntry(
                $domain,
                $domain,
                count($this->resolveWith(['types' => $types, 'domains' => [$domain], 'noDomain' => false])),
                in_array($domain, $this->domains, true)
            );
        }
        $entries[] = $this->facetEntry(
            self::NONE,
            self::LABEL_NO_DOMAIN,
            count($this->resolveWith(['types' => $types, 'domains' => [], 'noDomain' => true])),
            $this->noDomain
        );
        return $this->domainFacetList = array_values(array_filter($entries));
    }

    /** One facet entry, or null when it is unticked and would return nothing. */
    protected function facetEntry($value, string $label, int $count, bool $selected): ?array
    {
        if ($count === 0 && !$selected) {
            return null;
        }
        return ['value' => $value, 'label' => $label, 'count' => $count, 'selected' => $selected];
    }

    /**
     * Distinct values of a property across the given templates, via the Reference
     * module. Returns a flat, ordered list of value strings.
     *
     * @return string[]
     */
    protected function referenceValues(string $property, array $templateIds, bool $firstDigits = false): array
    {
        $view = $this->getView();
        if (!method_exists($view, 'references') && !$view->getHelperPluginManager()->has('references')) {
            return [];
        }
        $query = ['resource_template_id' => $templateIds];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        try {
            // The view helper's __invoke() takes no args; the query goes to list().
            $result = $view->references()->list(
                [$property],
                $query,
                [
                    'resource_name' => 'items',
                    'output' => 'associative',
                    'first_digits' => $firstDigits,
                    'sort_by' => 'alphabetic',
                ]
            );
        } catch (\Throwable $e) {
            return [];
        }
        // Be tolerant of the wrapper shape: result may be keyed by the field and
        // may nest the value map under "o:references".
        $data = $result[$property] ?? $result;
        $references = (is_array($data) && isset($data['o:references'])) ? $data['o:references'] : $data;
        if (!is_array($references)) {
            return [];
        }
        // Two possible shapes depending on the module's output mode:
        //   - associative: [value => count, ...]      -> values are the keys
        //   - list:        [['val' => value, ...], ...] -> values are each row's 'val'
        // Passing first_digits forces the module to the "list" shape regardless of
        // the requested "associative" output, so handle both.
        $values = [];
        foreach ($references as $key => $ref) {
            if (is_array($ref)) {
                if (array_key_exists('val', $ref)) {
                    $values[] = $ref['val'];
                }
            } else {
                $values[] = $key;
            }
        }
        // Drop empty values.
        return array_values(array_filter($values, function ($v) {
            return trim((string) $v) !== '';
        }));
    }
}
