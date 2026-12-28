<?php
namespace OmekaTheme\Helper;

use Laminas\View\Helper\AbstractHelper;

/**
 * Faceted search / results page for the ceramics archive.
 *
 * Backs the unified results page (designs/search.html) reached from the header
 * search-bar, the slide-in search panel, the home hero and the content-type
 * links. It searches item TITLES with "contains" and narrows by the columns of
 * the filter drawer. The drawer has two modes (columns()):
 *
 *   - SEARCH mode (zero or several content types selected, e.g. the header
 *     search): item type, decade and domain. Domain applies to Events and
 *     Documents only.
 *   - LIST mode (exactly one content type selected, e.g. ?types[]=18 from the
 *     home page): the type's own columns, and no type column -
 *       Organizations (18): decade, domain, org type (dcterms:type, vocab #3)
 *       Events (16)       : decade, domain, event type (dcterms:type, vocab #8)
 *       People (17)       : decade, domain, role in Events (ROLE_PROPS)
 *       Documents (15)    : decade, media type (MEDIA_KINDS), שיוך (template
 *                           of the dcterms:relation target: Org/Event/Person)
 *     The mode is fixed when the request is parsed, so the facet counts (which
 *     swap the state, see resolveWith()) cannot flip it.
 *
 * Params: q, types[], decades[], domains[], kinds[] (the type column of list
 * mode), roles[] (role property ids), links[] (template ids). decades[],
 * domains[], kinds[] and roles[] accept self::NONE. Params that do not belong
 * to the current mode/type are dropped in parseParams().
 *
 * Paths through the data graph (Relationships.md). The traversal RULES are
 * kept identical to ItemRelations / SecondDegreeResources and MUST NOT be
 * forked (see the SecondDegreeResources policy in CLAUDE.md):
 *
 *   - Document -> Event : Document references the Event via dcterms:relation (13)
 *   - Event    -> Person: Event references the Person via a role prop
 *                         (ItemRelations::ROLE_PROPS)
 *   - Event    -> Org   : Event references the Org via dcterms:relation (13)
 *                         or a role prop (as ItemRelations::events())
 *
 * People and Orgs have no date or domain of their own: their decade / domain is
 * that of the Events linked to them (agentsLinkedFromEvents(), AdvancedSearch
 * "lres", no Event hydrated). A Document's decade is its own dcterms:date, or,
 * when it has none, the dates of the Events it relates to.
 *
 * The columns combine as: across columns = AND, within a column = OR. Each
 * column is matched on its own: an Agent ticked for a decade and a domain may
 * match through two different Events. OR groups are resolved as separate
 * id-only (scalar) queries and combined with PHP set operations, so only the
 * visible cards are ever hydrated.
 *
 * Facet counts: each entry (except the search-mode type column) carries the
 * number of results the search would return with that entry as the column's
 * only selection and every OTHER column as it is (so a column's own selections
 * never change its counts). Unticked entries with a count of 0 are hidden;
 * ticked ones always show.
 *
 * The NONE entries:
 *
 *   - decades[]=none : Events/Documents with no date (a Document: no own date
 *                      and no dated related Event); People/Orgs linked to no
 *                      dated Event (including those with no Event at all).
 *   - domains[]=none : Events with no domain; Documents none of whose related
 *                      Events has a domain; People/Orgs linked to no Event with
 *                      a domain.
 *   - kinds[]=none   : items with none of the column's listed types - for
 *                      Orgs/Events every type present, so "no type" (ללא סוג);
 *                      for Documents every type but MEDIA_KINDS (אחר).
 *   - roles[]=none   : People holding no role in any Event (אחר).
 *
 * Results are shown in one section per selected content type, in the
 * content-type order (sections()), with no paging: each section renders its
 * first SECTION_BATCH cards and fetches the next batch on demand
 * (sectionResults() with an offset, served as a fragment by browse.phtml).
 * Each section is sorted by its displayed title, type tag excluded (see
 * sortSection()).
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
    const PROP_TYPE = 'dcterms:type';
    const PROP_RELATION = 'dcterms:relation';
    const PROP_RELATION_ID = 13;
    const PROP_DOMAIN = 'cidoc:P19i_was_made_for';

    /**
     * Role properties connecting an Event to an Agent (Person or
     * Organization). Exact mirror of ItemRelations::ROLE_PROPS - keep in sync.
     */
    const ROLE_PROPS = [501, 502, 512, 518, 511, 514, 503, 500, 506, 504];

    /** Document types with their own entry in the media-type column; the rest are "other". */
    const MEDIA_KINDS = ['הזמנה', 'קטלוג', 'עיתונות'];

    /** Relation-target templates of the Documents' שיוך column, in content-type order. */
    const LINK_TEMPLATES = [self::TPL_ORGANIZATION, self::TPL_EVENT, self::TPL_PERSON];

    /** Param value of the "none" entries. */
    const NONE = 'none';

    /** Event ids per Document-by-relation query (see documentsRelatedToEvents()). */
    const RELATION_BATCH = 50;

    /** Labels of the NONE entries. */
    const LABEL_UNDATED = 'ללא תאריך';
    const LABEL_NO_DOMAIN = 'ללא תחום';
    const LABEL_NO_KIND = 'ללא סוג';
    const LABEL_OTHER = 'אחר';

    /** Labels of the NONE entries on the Organizations list page, by default label. */
    const ORG_NONE_LABELS = [
        self::LABEL_UNDATED => 'חסר תאריך',
        self::LABEL_NO_DOMAIN => 'חסר תחום',
        self::LABEL_NO_KIND => 'חסר סוג',
    ];

    /** Cards per section on first render and per "load more" click. */
    const SECTION_BATCH = 8;


    /** @var \Omeka\Api\Manager */
    protected $api;

    /** @var int|null */
    protected $siteId;

    /** @var int|null The one selected content type (list mode), else null. */
    protected $singleTpl = null;

    // Parsed request state.
    protected $q = '';
    protected $types = [];
    protected $decades = [];
    protected $undated = false;
    protected $domains = [];
    protected $noDomain = false;
    protected $kinds = [];
    protected $noKind = false;
    protected $roles = [];
    protected $noRole = false;
    protected $links = [];

    /** @var array|null Memoized full result id list. */
    protected $resultIds = null;

    /** @var array Memoized result id lists per content type, keyed by template id. */
    protected $sectionIdCache = [];

    /** @var array Memoized Event id lists, keyed by query. */
    protected $eventCache = [];

    /** @var array Memoized scalarIds() results, keyed by serialized query. */
    protected $scalarCache = [];

    /** @var array|null Memoized Document -> relation targets map. */
    protected $documentRelationMap = null;

    /** @var array Memoized type-column values per template. */
    protected $kindValueCache = [];

    /** @var array|null Memoized role property id => label. */
    protected $roleLabelList = null;

    /** @var array|null Memoized columns. */
    protected $columnList = null;

    /** @var array|null Memoized facet entry lists. */
    protected $decadeFacetList = null;
    protected $domainFacetList = null;

    public function __invoke()
    {
        $view = $this->getView();
        $this->api = $view->api();
        $this->siteId = isset($view->site) ? $view->site->id() : null;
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
        $this->types = $this->intList($rawTypes, array_keys($this->contentTypes()));
        $this->singleTpl = count($this->types) === 1 ? $this->types[0] : null;

        $rawDecades = $this->stringList($query['decades'] ?? []);
        $this->undated = in_array(self::NONE, $rawDecades, true);
        $this->decades = array_values(array_filter(array_map('intval', $rawDecades)));

        $domains = $this->stringList($query['domains'] ?? []);
        $this->noDomain = in_array(self::NONE, $domains, true);
        $this->domains = array_values(array_diff($domains, [self::NONE]));

        $kinds = $this->stringList($query['kinds'] ?? []);
        $this->noKind = in_array(self::NONE, $kinds, true);
        $this->kinds = array_values(array_diff($kinds, [self::NONE]));

        $roles = $this->stringList($query['roles'] ?? []);
        $this->noRole = in_array(self::NONE, $roles, true);
        $this->roles = array_values(array_intersect(self::ROLE_PROPS, array_map('intval', $roles)));

        $this->links = array_values(array_intersect(
            self::LINK_TEMPLATES,
            array_map('intval', $this->stringList($query['links'] ?? []))
        ));

        // Drop the params the drawer does not show for this mode / type.
        $tpl = $this->singleTpl;
        if ($tpl === self::TPL_DOCUMENT) {
            $this->domains = [];
            $this->noDomain = false;
        }
        if (!in_array($tpl, [self::TPL_ORGANIZATION, self::TPL_EVENT, self::TPL_DOCUMENT], true)) {
            $this->kinds = [];
            $this->noKind = false;
        }
        if ($tpl !== self::TPL_PERSON) {
            $this->roles = [];
            $this->noRole = false;
        }
        if ($tpl !== self::TPL_DOCUMENT) {
            $this->links = [];
        }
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

    /** The one selected content type in list mode, else null. */
    public function singleType(): ?int
    {
        return $this->singleTpl;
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

    /** True when the search-mode domain column is active (Events and/or Documents selected). */
    public function domainColumnsEnabled(): bool
    {
        return in_array(self::TPL_EVENT, $this->types, true)
            || in_array(self::TPL_DOCUMENT, $this->types, true);
    }

    /**
     * The current selection as query params (empty ones left out): what the
     * sections' "load more" fragment URLs carry.
     */
    public function queryParams(): array
    {
        return array_filter([
            'q' => $this->q !== '' ? $this->q : null,
            'types' => $this->types,
            'decades' => $this->selectedDecades(),
            'domains' => $this->selectedDomains(),
            'kinds' => $this->noKind ? array_merge($this->kinds, [self::NONE]) : $this->kinds,
            'roles' => $this->noRole ? array_merge($this->roles, [self::NONE]) : $this->roles,
            'links' => $this->links,
        ], function ($v) {
            return $v !== null && $v !== [] && $v !== '';
        });
    }

    public function totalCount(): int
    {
        return count($this->computeResultIds());
    }

    /**
     * The result sections, in content-type order: one per selected type with at
     * least one result.
     *
     * @return array template id => ['label' => string, 'count' => int]
     */
    public function sections(): array
    {
        $sections = [];
        foreach ($this->contentTypes() as $tpl => $type) {
            $count = count($this->sectionIds($tpl));
            if ($count) {
                $sections[$tpl] = ['label' => $type['label'], 'count' => $count];
            }
        }
        return $sections;
    }

    /**
     * Result ids of one content type, in display order (sortSection()); []
     * when the type is not selected.
     *
     * @return int[]
     */
    public function sectionIds(int $tpl): array
    {
        if (!in_array($tpl, $this->types, true)) {
            return [];
        }
        if (!isset($this->sectionIdCache[$tpl])) {
            $this->sectionIdCache[$tpl] = $this->sortSection($tpl, $this->idsForType($tpl));
        }
        return $this->sectionIdCache[$tpl];
    }

    /**
     * One batch of a section's results, hydrated, in display order. Offset 0
     * is the section's first render; the "load more" fragment asks for the
     * following offsets. Only the batch is hydrated.
     *
     * @return \Omeka\Api\Representation\ItemRepresentation[]
     */
    public function sectionResults(int $tpl, int $offset = 0, int $limit = self::SECTION_BATCH): array
    {
        $slice = array_slice($this->sectionIds($tpl), max(0, $offset), $limit);
        if (!$slice) {
            return [];
        }
        $byId = [];
        foreach ($this->api->search('items', ['id' => $slice])->getContent() as $item) {
            $byId[$item->id()] = $item;
        }
        $ordered = [];
        foreach ($slice as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }
        return $ordered;
    }

    /**
     * Order a section's ids for display.
     *
     * Events and Documents: by year, oldest first (sortYears()); undated last.
     * People and Organizations: no year, so the title alone decides.
     *
     * Within that, by the title the cards display, without the type tag:
     * ComposeResourceTitle::sortKeys() supplies the text withoutType() starts
     * with, so the composed-title rules stay in that helper, and
     * ComposeResourceTitle::nameSortKey() the comparison: Hebrew titles before
     * all others, case-insensitive by code point, leading punctuation ignored,
     * untitled last; ties by id.
     *
     * @param int[] $ids
     * @return int[]
     */
    protected function sortSection(int $tpl, array $ids): array
    {
        $compose = $this->getView()->plugin('ComposeResourceTitle');
        $keys = $compose->sortKeys($ids, $tpl);
        $years = ($tpl === self::TPL_EVENT || $tpl === self::TPL_DOCUMENT) ? $this->sortYears($tpl, $ids) : null;
        $rows = [];
        foreach ($ids as $id) {
            [$group, $key] = $compose->nameSortKey($keys[$id] ?? '');
            $year = $years === null ? 0 : ($years[$id] ?? PHP_INT_MAX);
            $rows[] = [$year, $group, $key, $id];
        }
        usort($rows, function ($a, $b) {
            return $a <=> $b;
        });
        return array_column($rows, 3);
    }

    /**
     * The year each id sorts under: the earliest four-digit year in its own
     * dcterms:date. A Document (or Photograph) with none takes the earliest
     * year of the Events it relates to via dcterms:relation, the same fallback
     * as the decade column (documentDecadeBase()). Ids with no year are left
     * out.
     *
     * One DQL read of the ids' date values, plus one of the related Events'
     * for undated Documents; Omeka's visibility filters apply.
     *
     * @param int[] $ids
     * @return array id => year
     */
    protected function sortYears(int $tpl, array $ids): array
    {
        $years = $this->earliestYears($ids);
        if ($tpl !== self::TPL_DOCUMENT) {
            return $years;
        }
        $relations = $this->documentRelations();
        $eventsOf = [];
        foreach ($ids as $id) {
            if (isset($years[$id])) {
                continue;
            }
            foreach ($relations[$id] ?? [] as $target => $targetTpl) {
                if ($targetTpl === self::TPL_EVENT) {
                    $eventsOf[$id][] = $target;
                }
            }
        }
        if (!$eventsOf) {
            return $years;
        }
        $eventYears = $this->earliestYears(array_values(array_unique(array_merge(...array_values($eventsOf)))));
        foreach ($eventsOf as $id => $events) {
            foreach ($events as $event) {
                if (isset($eventYears[$event]) && (!isset($years[$id]) || $eventYears[$event] < $years[$id])) {
                    $years[$id] = $eventYears[$event];
                }
            }
        }
        return $years;
    }

    /**
     * Earliest four-digit year in each resource's dcterms:date values.
     *
     * @param int[] $ids
     * @return array id => year, ids without one left out
     */
    protected function earliestYears(array $ids): array
    {
        $years = [];
        if (!$ids) {
            return $years;
        }
        $dql = 'SELECT IDENTITY(v.resource) AS rid, v.value AS value'
            . ' FROM Omeka\Entity\Value v JOIN v.property p JOIN p.vocabulary voc'
            . " WHERE voc.prefix = 'dcterms' AND p.localName = 'date' AND v.resource IN (:ids)";
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = $this->entityManager()->createQuery($dql)
                ->setParameter('ids', $chunk)
                ->getArrayResult();
            foreach ($rows as $row) {
                if (!preg_match('/\d{4}/', (string) $row['value'], $m)) {
                    continue;
                }
                $rid = (int) $row['rid'];
                $year = (int) $m[0];
                if (!isset($years[$rid]) || $year < $years[$rid]) {
                    $years[$rid] = $year;
                }
            }
        }
        return $years;
    }

    /**
     * Doctrine's entity manager, reached through a representation's service
     * locator as ComposeResourceTitle::sortKeys() reaches it.
     *
     * @return \Doctrine\ORM\EntityManager
     */
    protected function entityManager()
    {
        return $this->api->read('vocabularies', 1)->getContent()
            ->getServiceLocator()->get('Omeka\EntityManager');
    }

    // ---- result id resolution (resolve-then-union) -------------------------

    protected function computeResultIds(): array
    {
        if ($this->resultIds === null) {
            $all = [];
            foreach ($this->types as $tpl) {
                foreach ($this->sectionIds($tpl) as $id) {
                    $all[$id] = true;
                }
            }
            $this->resultIds = array_keys($all);
        }
        return $this->resultIds;
    }

    /**
     * Resolve the result ids from the current filter state. Not memoized: the
     * facet counts call it (through resolveWith()) with the state swapped.
     */
    protected function resolveIds(): array
    {
        $all = [];
        foreach ($this->types as $tpl) {
            foreach ($this->idsForType($tpl) as $id) {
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

    /** True when the domain filter is set and applies to $tpl in the current mode. */
    protected function domainApplies(int $tpl): bool
    {
        if (!$this->domains && !$this->noDomain) {
            return false;
        }
        $applies = $this->singleTpl !== null
            ? [self::TPL_ORGANIZATION, self::TPL_EVENT, self::TPL_PERSON]
            : [self::TPL_EVENT, self::TPL_DOCUMENT];
        return in_array($tpl, $applies, true);
    }

    /**
     * Resolve one content type's result ids from the current filter state. Not
     * memoized (see resolveIds()); sectionIds() memoizes the unswapped state.
     * Params of other modes / types were already dropped by parseParams().
     */
    protected function idsForType(int $tpl): array
    {
        switch ($tpl) {
            case self::TPL_EVENT:
                // Own title + own decade, own domain, own type.
                $ids = $this->ownBase($tpl);
                if ($this->domainApplies($tpl)) {
                    $ids = array_values(array_intersect($ids, $this->eventsMatchingDomain()));
                }
                return $this->filterKinds($tpl, $ids);

            case self::TPL_DOCUMENT:
                // Own date (else the related Events'), domain through the related
                // Events (search mode), media type and relation-target type.
                $ids = $this->documentDecadeBase();
                if ($this->domainApplies($tpl)) {
                    $ids = array_values(array_intersect($ids, $this->documentsMatchingEventFilters($ids)));
                }
                $ids = $this->filterKinds($tpl, $ids);
                return $this->filterLinks($ids);

            case self::TPL_PERSON:
            case self::TPL_ORGANIZATION:
                // Title + own type (Orgs); decade, domain and role through Events.
                $base = $this->scalarIds($this->typeQuery($tpl));
                $ids = $this->agentsByDecade($tpl, $base);
                if ($this->domainApplies($tpl)) {
                    $ids = array_values(array_intersect($ids, $this->agentsByDomain($tpl, $base)));
                }
                $ids = $this->filterKinds($tpl, $ids);
                return $this->agentsByRole($ids);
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
            $query['property'] = array_merge($query['property'] ?? [], $this->decadeClauses($start));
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

    /**
     * Documents matching the title term and the selected decades. A Document
     * with its own dcterms:date is matched on it alone; one without is matched
     * on the dates of the Events it relates to (dcterms:relation). "Undated" =
     * no own date and no dated related Event.
     */
    protected function documentDecadeBase(): array
    {
        $base = $this->scalarIds($this->typeQuery(self::TPL_DOCUMENT));
        if (empty($this->decades) && !$this->undated) {
            return $base;
        }
        $withDate = $this->typeQuery(self::TPL_DOCUMENT);
        $withDate['property'][] = ['property' => self::PROP_DATE, 'type' => 'ex'];
        $noDate = array_diff($base, $this->scalarIds($withDate));
        $relations = $this->documentRelations();

        // Documents among $noDate related to at least one Event in $eventIds.
        $relatedTo = function (array $eventIds) use ($noDate, $relations) {
            $events = array_flip($eventIds);
            $out = [];
            foreach ($noDate as $doc) {
                foreach ($relations[$doc] ?? [] as $target => $targetTpl) {
                    if (isset($events[$target])) {
                        $out[] = $doc;
                        break;
                    }
                }
            }
            return $out;
        };

        $matched = [];
        foreach ($this->decades as $start) {
            $query = $this->typeQuery(self::TPL_DOCUMENT);
            $query['property'] = array_merge($query['property'] ?? [], $this->decadeClauses($start));
            foreach ($this->scalarIds($query) as $id) {
                $matched[$id] = true;
            }
            foreach ($relatedTo($this->eventIds($this->decadeClauses($start))) as $id) {
                $matched[$id] = true;
            }
        }
        if ($this->undated) {
            $datedDocs = $relatedTo($this->eventIds([['property' => self::PROP_DATE, 'type' => 'ex']]));
            foreach (array_diff($noDate, $datedDocs) as $id) {
                $matched[$id] = true;
            }
        }
        return array_values(array_intersect($base, array_keys($matched)));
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
     * Keep the ids whose own dcterms:type is one of the selected kinds, or
     * (kinds[]=none) none of the column's listed values (kindValues()).
     */
    protected function filterKinds(int $tpl, array $ids): array
    {
        if (!$this->kinds && !$this->noKind) {
            return $ids;
        }
        $matched = [];
        foreach ($this->kinds as $kind) {
            foreach ($this->itemsWithKind($tpl, $kind) as $id) {
                $matched[$id] = true;
            }
        }
        if ($this->noKind) {
            $listed = [];
            foreach ($this->kindValues($tpl) as $kind) {
                foreach ($this->itemsWithKind($tpl, $kind) as $id) {
                    $listed[$id] = true;
                }
            }
            foreach ($ids as $id) {
                if (!isset($listed[$id])) {
                    $matched[$id] = true;
                }
            }
        }
        return array_values(array_intersect($ids, array_keys($matched)));
    }

    /** Items of a template (title term applied) whose dcterms:type equals $kind. */
    protected function itemsWithKind(int $tpl, string $kind): array
    {
        $query = $this->typeQuery($tpl);
        $query['property'][] = ['property' => self::PROP_TYPE, 'type' => 'eq', 'text' => $kind];
        return $this->scalarIds($query);
    }

    /**
     * The values listed in a template's type column: Documents the fixed
     * MEDIA_KINDS, Orgs/Events every dcterms:type value present.
     */
    protected function kindValues(int $tpl): array
    {
        if ($tpl === self::TPL_DOCUMENT) {
            return self::MEDIA_KINDS;
        }
        if (!isset($this->kindValueCache[$tpl])) {
            $this->kindValueCache[$tpl] = array_map('strval', $this->referenceValues(self::PROP_TYPE, [$tpl]));
        }
        return $this->kindValueCache[$tpl];
    }

    /** Keep the Documents with a dcterms:relation target of a selected template. */
    protected function filterLinks(array $ids): array
    {
        if (!$this->links) {
            return $ids;
        }
        $relations = $this->documentRelations();
        $out = [];
        foreach ($ids as $id) {
            if (array_intersect($relations[$id] ?? [], $this->links)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Every Document's (title term applied) dcterms:relation targets: doc id =>
     * [target id => target template id]. One DQL read of the value rows, the
     * entity manager reached as ComposeResourceTitle::sortKeys() reaches it;
     * Omeka's visibility filters apply. Memoized.
     */
    protected function documentRelations(): array
    {
        if ($this->documentRelationMap !== null) {
            return $this->documentRelationMap;
        }
        $map = [];
        $ids = $this->scalarIds($this->typeQuery(self::TPL_DOCUMENT));
        if ($ids) {
            $em = $this->entityManager();
            $dql = 'SELECT IDENTITY(v.resource) AS rid, vr.id AS target, IDENTITY(vr.resourceTemplate) AS tpl'
                . ' FROM Omeka\Entity\Value v JOIN v.valueResource vr'
                . ' WHERE v.property = :prop AND v.resource IN (:ids)';
            foreach (array_chunk($ids, 1000) as $chunk) {
                $rows = $em->createQuery($dql)
                    ->setParameter('prop', self::PROP_RELATION_ID)
                    ->setParameter('ids', $chunk)
                    ->getArrayResult();
                foreach ($rows as $row) {
                    $map[(int) $row['rid']][(int) $row['target']] = (int) $row['tpl'];
                }
            }
        }
        return $this->documentRelationMap = $map;
    }

    /** People/Orgs among $base matching the selected decades through their Events. */
    protected function agentsByDecade(int $tpl, array $base): array
    {
        if (!$this->decades && !$this->undated) {
            return $base;
        }
        $matched = [];
        foreach ($this->decades as $start) {
            foreach ($this->agentsLinkedFromEvents($tpl, $this->decadeClauses($start)) as $id) {
                $matched[$id] = true;
            }
        }
        if ($this->undated) {
            // Linked to no dated Event (or to no Event at all).
            $dated = $this->agentsLinkedFromEvents($tpl, [['property' => self::PROP_DATE, 'type' => 'ex']]);
            foreach (array_diff($base, $dated) as $id) {
                $matched[$id] = true;
            }
        }
        return array_values(array_intersect($base, array_keys($matched)));
    }

    /** People/Orgs among $base matching the selected domains through their Events. */
    protected function agentsByDomain(int $tpl, array $base): array
    {
        $matched = [];
        foreach ($this->domains as $domain) {
            $clauses = [['property' => self::PROP_DOMAIN, 'type' => 'eq', 'text' => $domain]];
            foreach ($this->agentsLinkedFromEvents($tpl, $clauses) as $id) {
                $matched[$id] = true;
            }
        }
        if ($this->noDomain) {
            $withDomain = $this->agentsLinkedFromEvents($tpl, [['property' => self::PROP_DOMAIN, 'type' => 'ex']]);
            foreach (array_diff($base, $withDomain) as $id) {
                $matched[$id] = true;
            }
        }
        return array_values(array_intersect($base, array_keys($matched)));
    }

    /**
     * People among $ids credited by any Event under a selected role property,
     * or (roles[]=none) under none of them.
     */
    protected function agentsByRole(array $ids): array
    {
        if (!$this->roles && !$this->noRole) {
            return $ids;
        }
        $matched = [];
        foreach ($this->roles as $prop) {
            foreach ($this->agentsLinkedFromEvents(self::TPL_PERSON, [], [$prop]) as $id) {
                $matched[$id] = true;
            }
        }
        if ($this->noRole) {
            $credited = $this->agentsLinkedFromEvents(self::TPL_PERSON, [], self::ROLE_PROPS);
            foreach (array_diff($ids, $credited) as $id) {
                $matched[$id] = true;
            }
        }
        return array_values(array_intersect($ids, array_keys($matched)));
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
            $this->eventCache[$key] = $this->eventIds([['property' => $prop, 'type' => $type]]);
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
            foreach ($this->eventIds([['property' => $prop, 'type' => 'eq', 'text' => $value]]) as $id) {
                $ids[$id] = true;
            }
        }
        return $this->eventCache[$key] = array_keys($ids);
    }

    /** Ids of the site's Events (template 16) matching $clauses (all Events for []). */
    protected function eventIds(array $clauses): array
    {
        $query = ['resource_template_id' => self::TPL_EVENT];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        $query['property'] = $clauses;
        return $this->scalarIds($query);
    }

    /** The two dcterms:date clauses selecting the decade [$start, $start + 9]. */
    protected function decadeClauses(int $start): array
    {
        return [
            ['property' => self::PROP_DATE, 'type' => 'yrgte', 'text' => $start],
            ['property' => self::PROP_DATE, 'type' => 'yrlte', 'text' => $start + 9],
        ];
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
     * People (17) or Organizations (18) matching the title term that are
     * referenced by an Event (16) matching $eventClauses (every Event for []),
     * through $props: by default a role property (ROLE_PROPS) for People, and
     * dcterms:relation or a role property for Orgs - the same edges as
     * ItemRelations::events().
     *
     * The Event ids are resolved first (one memoized scalar query), then the
     * Agents in one id-only query using AdvancedSearch's "lres" type ("is
     * linked with resource with ID", an id array). It compiles to a single
     * values join with `resource IN (SELECT value_resource_id FROM value WHERE
     * resource_id IN (<Event ids>) AND property_id IN (<props>))`, the ids bound
     * as one array parameter, so no Event is hydrated and the number of Events
     * adds no joins (cf. the 61-join limit in documentsRelatedToEvents()).
     * It replaces reading every dated Event's values, which cost ~2,300 lazy-load
     * queries and 7-12s per request (optimization.md, 2026-12-16).
     *
     * Do NOT use "lkq" (the same subquery, given an Event query instead of
     * ids): AdvancedSearch resolves it with a nested $api->search() on the same
     * items adapter, core resets the adapter's placeholder counter on every
     * search, and the outer query then reuses a placeholder name already bound,
     * so the lkq id array overwrites e.g. the title term's LIKE parameter
     * ("Cardinality violation: 1241"). It only works when no other clause binds
     * a parameter first.
     */
    protected function agentsLinkedFromEvents(int $tpl, array $eventClauses, ?array $props = null): array
    {
        $eventIds = $this->eventIds($eventClauses);
        if (!$eventIds) {
            return [];
        }
        if ($props === null) {
            $props = $tpl === self::TPL_PERSON
                ? self::ROLE_PROPS
                : array_merge([self::PROP_RELATION_ID], self::ROLE_PROPS);
        }

        $query = $this->typeQuery($tpl);
        $query['property'][] = [
            'property' => $props,
            'type' => 'lres',
            'text' => $eventIds,
        ];
        return $this->scalarIds($query);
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

    // ---- drawer columns ----------------------------------------------------

    /**
     * The filter drawer's columns, in display order. Each column:
     *   ['name' => param name (without []), 'title' => heading,
     *    'class' => 'filter-col-<name>', 'disabled' => bool,
     *    'entries' => [['value' => ..., 'label' => string,
     *                   'count' => int|null, 'selected' => bool], ...]]
     * 'count' is null in the search-mode type column, which has no counts.
     */
    public function columns(): array
    {
        if ($this->columnList !== null) {
            return $this->columnList;
        }
        $tpl = $this->singleTpl;
        if ($tpl === null) {
            return $this->columnList = [
                $this->column('types', 'סוגי תוכן', $this->typeEntries()),
                $this->column('decades', 'שנים', $this->decadeFacets()),
                $this->column('domains', 'תחום', $this->domainFacets(), !$this->domainColumnsEnabled()),
            ];
        }
        $decadesTitle = $tpl === self::TPL_ORGANIZATION ? 'פעילוּת בשנים' : 'שנים';
        $columns = [$this->column('decades', $decadesTitle, $this->decadeFacets())];
        switch ($tpl) {
            case self::TPL_ORGANIZATION:
                $columns[] = $this->column('domains', 'תחומי אירועים', $this->domainFacets());
                $columns[] = $this->column('kinds', 'סוגי ארגונים', $this->kindFacets($tpl));
                break;
            case self::TPL_EVENT:
                $columns[] = $this->column('domains', 'תחום', $this->domainFacets());
                $columns[] = $this->column('kinds', 'סוג אירוע', $this->kindFacets($tpl));
                break;
            case self::TPL_PERSON:
                $columns[] = $this->column('domains', 'תחום', $this->domainFacets());
                $columns[] = $this->column('roles', 'תפקיד', $this->roleFacets());
                break;
            case self::TPL_DOCUMENT:
                $columns[] = $this->column('kinds', 'סוג מדיה', $this->kindFacets($tpl));
                $columns[] = $this->column('links', 'שיוך', $this->linkFacets());
                break;
        }
        return $this->columnList = $columns;
    }

    /** A NONE entry's label: the Organizations list page has its own wording. */
    protected function noneLabel(string $default): string
    {
        return $this->singleTpl === self::TPL_ORGANIZATION
            ? self::ORG_NONE_LABELS[$default]
            : $default;
    }

    protected function column(string $name, string $title, array $entries, bool $disabled = false): array
    {
        return [
            'name' => $name,
            'title' => $title,
            'class' => 'filter-col-' . $name,
            'disabled' => $disabled,
            'entries' => $entries,
        ];
    }

    /** Search-mode type checkboxes, in content-type order, without counts. */
    protected function typeEntries(): array
    {
        $entries = [];
        foreach ($this->typeFacets() as $type) {
            $entries[] = [
                'value' => $type['id'],
                'label' => $type['label'],
                'count' => null,
                'selected' => in_array($type['id'], $this->types, true),
            ];
        }
        return $entries;
    }

    /** Item-type checkboxes: [['id' => int, 'label' => string], ...] in content-type order. */
    public function typeFacets(): array
    {
        $facets = [];
        foreach ($this->contentTypes() as $id => $type) {
            $facets[] = ['id' => $id, 'label' => $type['label']];
        }
        return $facets;
    }

    /** ResourceTypeLabel's browsable content types: template id => entry, in display order. */
    protected function contentTypes(): array
    {
        return $this->getView()->plugin('ResourceTypeLabel')->contentTypes();
    }

    /**
     * Decade checkboxes, oldest first, then the "undated" entry:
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
        sort($starts);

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
            $this->noneLabel(self::LABEL_UNDATED),
            count($this->resolveWith(['decades' => [], 'undated' => true])),
            $this->undated
        );
        return $this->decadeFacetList = array_values(array_filter($entries));
    }

    /**
     * Domain checkboxes (custom vocab #9 values present on Events), then the
     * "no domain" entry, in the same shape as decadeFacets().
     *
     * In search mode the counts cover Events and Documents only: the domain
     * filter does not apply to People/Orgs there, so counting them would add
     * the same number to every entry. When neither Events nor Documents are
     * selected (the column is disabled until one is ticked), both are counted.
     * In list mode they cover the one selected type.
     */
    public function domainFacets(): array
    {
        if ($this->domainFacetList !== null) {
            return $this->domainFacetList;
        }
        $types = $this->singleTpl !== null
            ? $this->types
            : (array_values(array_intersect($this->types, [self::TPL_EVENT, self::TPL_DOCUMENT]))
                ?: [self::TPL_EVENT, self::TPL_DOCUMENT]);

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
            $this->noneLabel(self::LABEL_NO_DOMAIN),
            count($this->resolveWith(['types' => $types, 'domains' => [], 'noDomain' => true])),
            $this->noDomain
        );
        return $this->domainFacetList = array_values(array_filter($entries));
    }

    /**
     * List-mode type column (org type, event type or media type), then the
     * NONE entry: "חסר סוג" for Orgs, "ללא סוג" for Events, "אחר" for Documents.
     */
    protected function kindFacets(int $tpl): array
    {
        $entries = [];
        foreach ($this->kindValues($tpl) as $kind) {
            $entries[] = $this->facetEntry(
                $kind,
                $kind,
                count($this->resolveWith(['kinds' => [$kind], 'noKind' => false])),
                in_array($kind, $this->kinds, true)
            );
        }
        $entries[] = $this->facetEntry(
            self::NONE,
            $tpl === self::TPL_DOCUMENT ? self::LABEL_OTHER : $this->noneLabel(self::LABEL_NO_KIND),
            count($this->resolveWith(['kinds' => [], 'noKind' => true])),
            $this->noKind
        );
        return array_values(array_filter($entries));
    }

    /** People's role column: one entry per role property, then "אחר" (no role). */
    protected function roleFacets(): array
    {
        $entries = [];
        foreach ($this->roleLabels() as $prop => $label) {
            $entries[] = $this->facetEntry(
                $prop,
                $label,
                count($this->resolveWith(['roles' => [$prop], 'noRole' => false])),
                in_array($prop, $this->roles, true)
            );
        }
        $entries[] = $this->facetEntry(
            self::NONE,
            self::LABEL_OTHER,
            count($this->resolveWith(['roles' => [], 'noRole' => true])),
            $this->noRole
        );
        return array_values(array_filter($entries));
    }

    /** Documents' שיוך column: one entry per relation-target content type. */
    protected function linkFacets(): array
    {
        $types = $this->contentTypes();
        $entries = [];
        foreach (self::LINK_TEMPLATES as $tpl) {
            $entries[] = $this->facetEntry(
                $tpl,
                $types[$tpl]['label'] ?? (string) $tpl,
                count($this->resolveWith(['links' => [$tpl]])),
                in_array($tpl, $this->links, true)
            );
        }
        return array_values(array_filter($entries));
    }

    /**
     * Role property id => label, in ROLE_PROPS order. The label is the Event
     * template's alternate label for the property, falling back to the
     * property label - the rule of ItemRelations::roleHeading().
     */
    protected function roleLabels(): array
    {
        if ($this->roleLabelList !== null) {
            return $this->roleLabelList;
        }
        try {
            $template = $this->api->read('resource_templates', self::TPL_EVENT)->getContent();
        } catch (\Exception $e) {
            $template = null;
        }
        $labels = [];
        foreach (self::ROLE_PROPS as $prop) {
            $label = '';
            if ($template) {
                $templateProperty = $template->resourceTemplateProperty($prop);
                if ($templateProperty && $templateProperty->alternateLabel()) {
                    $label = (string) $templateProperty->alternateLabel();
                }
            }
            if ($label === '') {
                try {
                    $label = (string) $this->api->read('properties', ['id' => $prop])->getContent()->label();
                } catch (\Exception $e) {
                    $label = (string) $prop;
                }
            }
            $labels[$prop] = $label;
        }
        return $this->roleLabelList = $labels;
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
