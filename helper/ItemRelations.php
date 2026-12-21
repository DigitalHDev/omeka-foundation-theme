<?php
namespace OmekaTheme\Helper;

use Laminas\View\Helper\AbstractHelper;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;

/**
 * Connection lookups for the redesigned item pages: Person / Organization
 * (Designs/item.html) and Document / Photograph / Event (Designs/item-child.html).
 * Returns resource/media objects (not rendered HTML) so the templates can build
 * the bespoke "related items" grid and the media gallery.
 *
 * The traversal RULES are kept identical to SecondDegreeResources and
 * view/common/resource-page-block-layout/linked-resources.phtml — this helper
 * does NOT fork them (see the SecondDegreeResources usage policy in CLAUDE.md):
 *
 *   - Person  -> Event  : Event references the Person via a creator-role
 *                         property (ceramic:creator 501 and its sibling roles).
 *   - Org     -> Event  : Event references the Org via dcterms:relation (13)
 *                         [affiliation/host] and/or via the same creator-role
 *                         properties [credits] — an Organization is a valid
 *                         value of any role property (see ROLE_PROPS).
 *   - Event   -> Document / Photograph : the Doc/Photo references the Event via
 *                         dcterms:relation (13) [reverse].
 *   - Org     -> Document (own publications, Organization pages only) : the
 *                         Document credits the Org through one of
 *                         DIRECT_DOC_PROPS [reverse]. A first-degree edge, not
 *                         a traversal through an Event.
 *   - Doc/Photo -> Event, Event -> Org : forward dcterms:relation (13); used for
 *                         the item page's "back to" parent bar.
 *
 * Usage from a template:
 *   $relations = $this->ItemRelations();
 *   $events    = $relations->events($item);
 *   $docs      = $relations->relatedByTemplate($events, ItemRelations::TPL_DOCUMENT);
 *   $tiles     = $relations->galleryTiles($item);
 */
class ItemRelations extends AbstractHelper
{
    const TPL_DOCUMENT = 15;
    const TPL_EVENT = 16;
    const TPL_PERSON = 17;
    const TPL_ORGANIZATION = 18;
    const TPL_PHOTOGRAPH = 20;

    const PROP_RELATION = 13;   // dcterms:relation
    const PROP_PUBLISHER = 515; // ceramic:publisher
    const PROP_CREATOR = 501;   // ceramic:creator
    const PROP_CURATOR = 502;   // ceramic:curator

    /**
     * Creator-role properties connecting an Event to an Agent — a Person OR an
     * Organization. Their data type is custom vocab #1 ("Agents" = item set
     * 868), which holds both templates, so either may be the value of any of
     * them. This constant is the source of truth for the role set
     * (Relationships.md §2); the list in linked-resources.phtml is legacy and
     * unreachable for templates 15/16/17/18/20.
     *
     * The order below is the Event template's own declaration order and drives
     * group order on a Person/Organization page (eventsByRole()). The creators
     * cloud (creatorGroups()) orders its groups creator, curator, then the
     * rest by label.
     */
    const ROLE_PROPS = [501, 502, 512, 518, 511, 514, 503, 500, 506, 504];

    /**
     * Document -> Agent *credit* properties, used only to list an Organization's
     * own publications (Relationships.md §3). This is a first-degree edge and is
     * NOT part of the Event-mediated traversal above. Read by directDocuments(),
     * which is Organization-only, and by HomeGraph::orgDescendantPool() for the
     * home page's "Selected items" grid (Documents and Photographs there).
     *
     * Site-wide only 13, 515 and 501 currently carry Organization values; the
     * remaining role properties are person-only in the present data but are
     * listed so the set stays correct if that changes. They cost nothing —
     * subjectsAny() ORs the whole set into one search.
     *
     * Deliberately EXCLUDES 522 `ארגונים מוזכרים` and 523 `א/נשים מוזכרים`:
     * being mentioned in a document is not authorship of it, and folding those
     * in would list every venue named in a catalogue among that venue's own
     * publications.
     */
    const DIRECT_DOC_PROPS = [self::PROP_RELATION, self::PROP_PUBLISHER, 519, 505, 512, 503, 501];

    /** Literal dcterms:type value that marks a Document as an embedded video. */
    const VIDEO_TYPE = 'וידאו';

    /** @var \Omeka\Api\Manager */
    protected $api;

    /** @var int|null */
    protected $siteId;

    /**
     * @var array Memoized subject queries. Keys are "targetId-templateId-propertyId"
     * for subjects() and "targetId-templateId-any:id,id,…" for subjectsAny().
     */
    protected $subjectCache = [];

    /** @var array Memoized role labels, keyed by role property id. */
    protected $roleLabelCache = [];

    public function __invoke()
    {
        $view = $this->getView();
        $this->api = $view->api();
        $this->siteId = isset($view->site) ? $view->site->id() : null;
        return $this;
    }

    /**
     * First-degree Events connected to a Person or Organization, de-duplicated
     * and sorted by dcterms:date (ascending; undated last).
     *
     * A Person is reached through the creator-role properties only. An
     * Organization is reached through dcterms:relation (13, affiliation/host)
     * AND the role properties (credits) — most role-linked Orgs have no
     * property-13 Event at all.
     *
     * @return AbstractResourceEntityRepresentation[]
     */
    public function events(AbstractResourceEntityRepresentation $item)
    {
        $templateId = $this->templateId($item);
        if ($templateId === self::TPL_PERSON) {
            $props = self::ROLE_PROPS;
        } elseif ($templateId === self::TPL_ORGANIZATION) {
            $props = array_merge([self::PROP_RELATION], self::ROLE_PROPS);
        } else {
            $props = [self::PROP_RELATION];
        }

        $events = [];
        foreach ($props as $pid) {
            foreach ($this->subjects($item->id(), self::TPL_EVENT, $pid) as $event) {
                $events[$event->id()] = $event;
            }
        }
        $events = array_values($events);
        $this->sortByDate($events);
        return $events;
    }

    /**
     * Second-degree resources of a given template referenced by the supplied
     * Events via dcterms:relation, de-duplicated and sorted by date.
     *
     * @param AbstractResourceEntityRepresentation[] $events
     * @param int $templateId One of TPL_DOCUMENT / TPL_PHOTOGRAPH.
     * @return AbstractResourceEntityRepresentation[]
     */
    public function relatedByTemplate(array $events, $templateId)
    {
        $resources = [];
        foreach ($events as $event) {
            foreach ($this->subjects($event->id(), $templateId, self::PROP_RELATION) as $resource) {
                $resources[$resource->id()] = $resource;
            }
        }
        $resources = array_values($resources);
        $this->sortByDate($resources);
        return $resources;
    }

    /**
     * Events an Agent (Person or Organization) took part in, grouped by the
     * relationship (role) under which they are linked — not only as creator.
     * Each group is one creator-role property that yields events, with its
     * events sorted by date. The group label is the property's Event-template
     * alternate label, so it appears in the site language.
     *
     * An Organization additionally relates to Events through dcterms:relation
     * (13), which is affiliation rather than a role: those Events are returned
     * as one leading *unlabeled* group. Role groups win — an Event reachable
     * both ways is listed under its role only, never twice.
     *
     * Any other template keeps the single unlabeled group from events().
     *
     * @return array[] Each: ['label' => string, 'events' => resource[]]
     */
    public function eventsByRole(AbstractResourceEntityRepresentation $item)
    {
        $templateId = $this->templateId($item);
        if (!in_array($templateId, [self::TPL_PERSON, self::TPL_ORGANIZATION], true)) {
            $events = $this->events($item);
            return $events ? [['label' => '', 'events' => $events]] : [];
        }

        $groups = [];
        $claimed = [];
        foreach (self::ROLE_PROPS as $pid) {
            $events = array_values($this->subjects($item->id(), self::TPL_EVENT, $pid));
            if (!$events) {
                continue;
            }
            $this->sortByDate($events);
            foreach ($events as $event) {
                $claimed[$event->id()] = true;
            }
            $groups[] = [
                'label' => $this->roleHeading($events[0], $pid),
                'events' => $events,
            ];
        }

        if ($templateId === self::TPL_ORGANIZATION) {
            $affiliated = [];
            foreach ($this->subjects($item->id(), self::TPL_EVENT, self::PROP_RELATION) as $event) {
                if (!isset($claimed[$event->id()])) {
                    $affiliated[] = $event;
                }
            }
            if ($affiliated) {
                $this->sortByDate($affiliated);
                array_unshift($groups, ['label' => '', 'events' => $affiliated]);
            }
        }

        return $groups;
    }

    /**
     * An Organization's OWN publications: Documents that credit this Org
     * directly through one of DIRECT_DOC_PROPS, deduplicated and date-sorted.
     *
     * First degree — no Event is involved. Returns [] for any other template:
     * a Person page's "מדיה" section is the Event-mediated list produced by
     * relatedByTemplate() and must not change (Relationships.md §4).
     *
     * @return AbstractResourceEntityRepresentation[]
     */
    public function directDocuments(AbstractResourceEntityRepresentation $item)
    {
        if ($this->templateId($item) !== self::TPL_ORGANIZATION) {
            return [];
        }
        $documents = array_values($this->subjectsAny(
            $item->id(),
            self::TPL_DOCUMENT,
            self::DIRECT_DOC_PROPS
        ));
        $this->sortByDate($documents);
        return $documents;
    }

    /**
     * An Organization's second-degree Documents — those referencing its Events —
     * grouped by the relationship under which the Org took part in the Event, so
     * the headings match the "אירועים" section above them verbatim. The
     * dcterms:relation (13) affiliation group leads and stays unlabeled, exactly
     * as in eventsByRole().
     *
     * Two levels of de-duplication:
     *  - across groups: first group wins, so a Document is never listed twice
     *    (mirrors eventsByRole()'s rule for Events);
     *  - against $excludeIds: pass directDocuments()'s ids so a Document
     *    carrying dcterms:relation to BOTH the Org and one of its Events is
     *    listed under "מדיה" only.
     *
     * Adds no queries over the flat relatedByTemplate() call it replaces —
     * subjects() memoizes per (event, template, property) and these are the same
     * Events, visited per group instead of as one list.
     *
     * Organization-only; returns [] for any other template.
     *
     * @param int[] $excludeIds Document ids already rendered elsewhere.
     * @return array[] Each: ['label' => string, 'documents' => resource[]]
     */
    public function docsFromEventsByRole(AbstractResourceEntityRepresentation $item, array $excludeIds = [])
    {
        if ($this->templateId($item) !== self::TPL_ORGANIZATION) {
            return [];
        }
        $seen = array_fill_keys($excludeIds, true);
        $groups = [];
        foreach ($this->eventsByRole($item) as $group) {
            $documents = [];
            foreach ($this->relatedByTemplate($group['events'], self::TPL_DOCUMENT) as $document) {
                if (isset($seen[$document->id()])) {
                    continue;
                }
                $seen[$document->id()] = true;
                $documents[] = $document;
            }
            if ($documents) {
                $groups[] = ['label' => $group['label'], 'documents' => $documents];
            }
        }
        return $groups;
    }

    /**
     * All of an Organization's Documents in one list, for its page's single
     * "מדיה" section: its own (directDocuments(), first degree) and those of
     * its Events (relatedByTemplate() over events(), second degree), each
     * Document once, sorted by date. Adds no queries over directDocuments()
     * plus docsFromEventsByRole(), which it replaces on the page: subjects()
     * memoizes, and these are the same Events.
     *
     * Organization-only; returns [] for any other template. A Person page's
     * "מדיה" stays relatedByTemplate($events, TPL_DOCUMENT).
     *
     * @return AbstractResourceEntityRepresentation[]
     */
    public function orgDocuments(AbstractResourceEntityRepresentation $item)
    {
        if ($this->templateId($item) !== self::TPL_ORGANIZATION) {
            return [];
        }
        $documents = [];
        foreach ($this->directDocuments($item) as $document) {
            $documents[$document->id()] = $document;
        }
        foreach ($this->relatedByTemplate($this->events($item), self::TPL_DOCUMENT) as $document) {
            $documents[$document->id()] = $document;
        }
        $documents = array_values($documents);
        $this->sortByDate($documents);
        return $documents;
    }

    /**
     * The People credited on an Organization's Events, for its page's
     * "א.נשים" section: the Events of events() (dcterms:relation and the role
     * properties), then forward via ROLE_PROPS on each, read through
     * eventAgents() (creatorGroups(), People only). Any role, each Person
     * once; Organizations credited on the same Events are left out. Sorted by
     * name (ComposeResourceTitle::nameSortKey(): Hebrew first), ties by id.
     *
     * No queries of its own: creatorGroups() reads the Events' loaded values,
     * as the Event cards' participants column already does.
     *
     * Organization-only; returns [] for any other template.
     *
     * @return AbstractResourceEntityRepresentation[]
     */
    public function eventPeople(AbstractResourceEntityRepresentation $item)
    {
        if ($this->templateId($item) !== self::TPL_ORGANIZATION) {
            return [];
        }
        return $this->agentsOfEvents($item, self::TPL_PERSON);
    }

    /**
     * The Organizations of a Person's Events, for their page's "ארגונים"
     * section: the Events of events() (the role properties), then forward to
     * each Event's Organizations through eventAgents() - its host
     * (dcterms:relation) and those credited under any role property. Each
     * Organization once, sorted by name as eventPeople().
     *
     * No queries of its own beyond events(), as eventPeople().
     *
     * Person-only; returns [] for any other template.
     *
     * @return AbstractResourceEntityRepresentation[]
     */
    public function eventOrganizations(AbstractResourceEntityRepresentation $item)
    {
        if ($this->templateId($item) !== self::TPL_PERSON) {
            return [];
        }
        return $this->agentsOfEvents($item, self::TPL_ORGANIZATION);
    }

    /**
     * The Agents of one template on all of an item's Events (events(), then
     * eventAgents() on each), each once, sorted by name. Shared by
     * eventPeople() and eventOrganizations().
     *
     * @param int $templateId TPL_PERSON or TPL_ORGANIZATION.
     * @return AbstractResourceEntityRepresentation[]
     */
    protected function agentsOfEvents(AbstractResourceEntityRepresentation $item, $templateId)
    {
        $agents = [];
        foreach ($this->events($item) as $event) {
            foreach ($this->eventAgents($event, $templateId) as $agent) {
                $agents[$agent->id()] = $agent;
            }
        }
        return $this->sortByName($agents);
    }

    /**
     * Build the "דפדוף" gallery tiles from the Documents and Photographs
     * connected to this Person/Org (second degree, via their Events).
     *
     *  - A Document/Photograph whose dcterms:type is "וידאו" yields one video
     *    tile played from its bibo:uri (YouTube).
     *  - Otherwise every image media file yields one tile. When a source has
     *    more than one media file, the media's own title is appended to the
     *    composed document caption so the tiles are distinguishable.
     *
     * @return array[] Each: ['kind'=>'image'|'video', 'thumb'=>str, 'full'=>str,
     *                        'embed'=>str|null, 'caption'=>str]
     */
    public function galleryTiles(AbstractResourceEntityRepresentation $item)
    {
        $events = $this->events($item);
        $sources = array_merge(
            $this->relatedByTemplate($events, self::TPL_DOCUMENT),
            $this->relatedByTemplate($events, self::TPL_PHOTOGRAPH)
        );

        $tiles = [];
        foreach ($sources as $source) {
            $tiles = array_merge($tiles, $this->tilesForSource($source));
        }
        return $tiles;
    }

    /**
     * Gallery tiles for a single Document/Photograph's own media, in the same
     * shape as galleryTiles(). Used by the Document item page, whose results
     * grid shows the item's own files rather than second-degree resources.
     *
     * @return array[] See galleryTiles().
     */
    public function mediaTiles(AbstractResourceEntityRepresentation $resource)
    {
        return $this->tilesForSource($resource);
    }

    /**
     * The resource shown in the item page's "back to" parent bar.
     *
     *  - Document / Photograph (15/20): the resource it references via
     *    dcterms:relation (13). An Event is preferred, since that is the
     *    canonical edge; a directly-referenced Org or Person is accepted as a
     *    fallback (both occur in the data — see Relationships.md §3).
     *  - Event (16): the Organization it references via dcterms:relation (13).
     *
     * @return AbstractResourceEntityRepresentation|null
     */
    public function parentResource(AbstractResourceEntityRepresentation $item)
    {
        $templateId = $this->templateId($item);
        if (!in_array($templateId, [self::TPL_DOCUMENT, self::TPL_PHOTOGRAPH, self::TPL_EVENT], true)) {
            return null;
        }

        $wanted = $templateId === self::TPL_EVENT ? self::TPL_ORGANIZATION : self::TPL_EVENT;
        $fallback = null;
        foreach ((array) $item->value('dcterms:relation', ['all' => true]) as $value) {
            $linked = $value->valueResource();
            if (!$linked) {
                continue;
            }
            if ($this->templateId($linked) === $wanted) {
                return $linked;
            }
            if (!$fallback) {
                $fallback = $linked;
            }
        }
        return $templateId === self::TPL_EVENT ? null : $fallback;
    }

    /**
     * The text of the item page's "back to" parent-bar link, without the
     * "חזרה אל: " prefix. Takes the resource parentResource() returned.
     *
     *  - Event (16): "<dcterms:type> - <event title>, <org>, <year>". The
     *    Organization is the Event's own parentResource(), so this forks no
     *    traversal rule; the type falls back to the section label (אירועים)
     *    when the Event carries no dcterms:type.
     *  - Person (17) / Organization (18): "<section label>, <title>".
     *
     * Labels come from the ResourceTypeLabel helper, which owns the
     * template -> label mapping the hero prints as its .hero-label.
     *
     * @return string
     */
    public function parentLinkTitle(AbstractResourceEntityRepresentation $parent)
    {
        $label = (string) $this->getView()->ResourceTypeLabel($parent);
        if ($this->templateId($parent) !== self::TPL_EVENT) {
            return $this->joinTitleParts([$label, $parent->displayTitle()]);
        }

        $type = trim((string) $parent->value('dcterms:type'));
        $type = $type !== '' ? $type : $label;
        $head = $type !== ''
            ? $type . ' - ' . $parent->displayTitle()
            : $parent->displayTitle();
        $org = $this->parentResource($parent);

        return $this->joinTitleParts([
            $head,
            $org ? $org->displayTitle() : '',
            trim((string) $parent->value('dcterms:date')),
        ]);
    }

    /**
     * Join non-empty, trimmed parts with ", ".
     *
     * @param string[] $parts
     * @return string
     */
    protected function joinTitleParts(array $parts)
    {
        $clean = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part !== '') {
                $clean[] = $part;
            }
        }
        return implode(', ', $clean);
    }

    /**
     * Agents — People and Organizations — credited on an item, grouped by the
     * creator-role property that links them. Feeds the ".creators-link-cloud"
     * block. Within a group, People come first, then Organizations, each in the
     * order the values appear on the Event; the two are not distinguished
     * visually.
     *
     * Groups are ordered creator (501), curator (502), then the other roles
     * by label, ascending — not in ROLE_PROPS order.
     *
     * The role edges live on the Event (Event -> Agent, forward), so a
     * Document/Photograph borrows the groups of the Event it belongs to.
     *
     * @return array[] Each: ['label' => string, 'agents' => resource[]]
     */
    public function creatorGroups(AbstractResourceEntityRepresentation $item)
    {
        if ($this->templateId($item) !== self::TPL_EVENT) {
            $parent = $this->parentResource($item);
            return $parent && $this->templateId($parent) === self::TPL_EVENT
                ? $this->creatorGroups($parent)
                : [];
        }

        $byProperty = [];
        foreach ($item->values() as $info) {
            $propertyId = $info['property']->id();
            if (!in_array($propertyId, self::ROLE_PROPS, true)) {
                continue;
            }
            foreach ($info['values'] as $value) {
                $linked = $value->valueResource();
                $linkedTemplate = $linked ? $this->templateId($linked) : null;
                if ($linkedTemplate === self::TPL_PERSON) {
                    $byProperty[$propertyId]['people'][$linked->id()] = $linked;
                } elseif ($linkedTemplate === self::TPL_ORGANIZATION) {
                    $byProperty[$propertyId]['orgs'][$linked->id()] = $linked;
                }
            }
        }

        // Group order: creator (501), then curator (502), then every other
        // role by its label, ascending (ties in ROLE_PROPS order).
        $lead = [];
        $rest = [];
        foreach (self::ROLE_PROPS as $index => $propertyId) {
            if (empty($byProperty[$propertyId])) {
                continue;
            }
            $agents = array_merge(
                array_values($byProperty[$propertyId]['people'] ?? []),
                array_values($byProperty[$propertyId]['orgs'] ?? [])
            );
            $group = [
                'label' => $this->roleHeading($item, $propertyId),
                'agents' => $agents,
            ];
            if ($propertyId === self::PROP_CREATOR || $propertyId === self::PROP_CURATOR) {
                $lead[$propertyId] = $group;
            } else {
                $rest[] = [$group['label'], $index, $group];
            }
        }
        ksort($lead);
        usort($rest, function ($a, $b) {
            return [$a[0], $a[1]] <=> [$b[0], $b[1]];
        });
        return array_merge(array_values($lead), array_column($rest, 2));
    }

    /**
     * The Agents of one template on an Event, for the Event page's "ארגונים"
     * and "א.נשים" sections: every Agent of that template creatorGroups()
     * returns (any role property) and, for Organizations, the Organizations
     * the Event references through dcterms:relation (13) — its host, the
     * parent bar's target. Each Agent once, sorted by name
     * (ComposeResourceTitle::nameSortKey(): Hebrew first), ties by id.
     *
     * No queries of its own: both edges are forward values already loaded on
     * the Event. ceramic:mentionedOrganization / ceramic:mentionedPerson
     * (522/523) are left out — being mentioned is not taking part, and the
     * page's details drawer lists them.
     *
     * Event-only; returns [] for any other template.
     *
     * @param int $templateId TPL_PERSON or TPL_ORGANIZATION.
     * @return AbstractResourceEntityRepresentation[]
     */
    public function eventAgents(AbstractResourceEntityRepresentation $event, $templateId)
    {
        if ($this->templateId($event) !== self::TPL_EVENT) {
            return [];
        }
        $agents = [];
        if ($templateId === self::TPL_ORGANIZATION) {
            foreach ((array) $event->value('dcterms:relation', ['all' => true]) as $value) {
                $linked = $value->valueResource();
                if ($linked && $this->templateId($linked) === self::TPL_ORGANIZATION) {
                    $agents[$linked->id()] = $linked;
                }
            }
        }
        foreach ($this->creatorGroups($event) as $group) {
            foreach ($group['agents'] as $agent) {
                if ($this->templateId($agent) === $templateId) {
                    $agents[$agent->id()] = $agent;
                }
            }
        }
        return $this->sortByName($agents);
    }

    /**
     * Everyone credited on an Event, as escaped HTML: every Agent
     * creatorGroups() returns, all role properties merged into one list with
     * no role labels, each Agent once, sorted by name
     * (ComposeResourceTitle::nameSortKey(): Hebrew first). Each name links to
     * the Agent's page; names are separated by a space and the spaces inside
     * a name are no-break spaces, so a name never wraps. '' when there is
     * none. The participants column of an Event card in the search results.
     *
     * @return string HTML
     */
    public function participantLinks(AbstractResourceEntityRepresentation $event)
    {
        $escape = $this->getView()->plugin('escapeHtml');
        $compose = $this->getView()->plugin('ComposeResourceTitle');
        $rows = [];
        foreach ($this->creatorGroups($event) as $group) {
            foreach ($group['agents'] as $agent) {
                $name = trim((string) $agent->displayTitle());
                if ($name !== '') {
                    $rows[$agent->id()] = array_merge($compose->nameSortKey($name), [$agent->id(), $agent, $name]);
                }
            }
        }
        usort($rows, function ($a, $b) {
            return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]];
        });
        $links = [];
        foreach ($rows as $row) {
            $links[] = '<a href="' . $escape($row[3]->url()) . '">'
                . str_replace(' ', '&nbsp;', $escape($row[4])) . '</a>';
        }
        return implode(' ', $links);
    }

    /**
     * Documents and Photographs referencing the supplied Events, merged into one
     * date-sorted list. Both templates are always traversed as a pair.
     *
     * @param AbstractResourceEntityRepresentation[] $events
     * @return AbstractResourceEntityRepresentation[]
     */
    public function relatedDocsAndPhotos(array $events)
    {
        $resources = [];
        foreach ([self::TPL_DOCUMENT, self::TPL_PHOTOGRAPH] as $templateId) {
            foreach ($this->relatedByTemplate($events, $templateId) as $resource) {
                $resources[$resource->id()] = $resource;
            }
        }
        $resources = array_values($resources);
        $this->sortByDate($resources);
        return $resources;
    }

    /**
     * Target of the hero thumbnail's "open file" affordance: the original media
     * file, or the YouTube link for a video Document. Null when the item carries
     * neither.
     *
     * @return array|null ['url' => string, 'label' => string]
     */
    public function primaryFileLink(AbstractResourceEntityRepresentation $resource)
    {
        if ($this->isVideo($resource)) {
            $uri = $this->uriValue($resource, 'bibo:uri');
            return $uri === '' ? null : ['url' => $uri, 'label' => 'צפייה בסרטון'];
        }
        foreach ($resource->media() as $media) {
            $url = $media->originalUrl();
            if ($url) {
                return ['url' => $url, 'label' => 'פתיחת קובץ'];
            }
        }
        return null;
    }

    /**
     * Flatten a resource into the column data used by an "archive-item" card in
     * the related-items grid.
     *
     * Events have no media of their own, so their card visual is borrowed from a
     * Document connected to the Event (see eventThumbnail()). The pick is random,
     * so the image varies between requests.
     *
     * 'composed' is the ComposeResourceTitle title the card grid displays - the
     * same helper that already captions the gallery/lightbox tiles in
     * tilesForSource(). When the card is going to print the type chip above the
     * title ('showType'), the type is taken out of the composed title so it is
     * not said twice; ComposeResourceTitle::withoutType() owns that rule.
     * 'name' stays the plain display title, for the list view's own columns.
     *
     * A resource with no image of its own (and, for an Event, no Document to
     * borrow one from) falls back to the per-template placeholder;
     * 'isPlaceholder' tells the card to add .is-placeholder, which sizes the
     * stand-in down instead of letting it fill the tile.
     *
     * 'year' is the first four digits of 'date' (the raw date when it has
     * none): the Event card's year column.
     *
     * @param bool $showType Whether the caller renders the .item-type-grid chip.
     * @return array ['url','thumb','isPlaceholder','type','showType','name',
     *                'composed','artist','date','year','medium']
     */
    public function cardData(AbstractResourceEntityRepresentation $resource, $showType = true)
    {
        $template = $resource->resourceTemplate();
        $type = $this->literal($resource, 'dcterms:type');
        if ($type === '' && $template) {
            $type = $template->label();
        }
        $thumb = $resource->thumbnailDisplayUrl('medium')
            ?: $resource->thumbnailDisplayUrl('large');
        if (!$thumb && $this->templateId($resource) === self::TPL_EVENT) {
            $thumb = $this->eventThumbnail($resource);
        }
        $isPlaceholder = false;
        if (!$thumb) {
            $placeholder = $this->getView()->plugin('ResourcePlaceholder');
            $thumb = $placeholder($resource);
            $isPlaceholder = (bool) $thumb;
        }
        $showType = $showType && $type !== '';
        $compose = $this->getView()->plugin('ComposeResourceTitle');
        $date = $this->literal($resource, 'dcterms:date');
        return [
            'url' => $resource->url(),
            'thumb' => $thumb,
            'isPlaceholder' => $isPlaceholder,
            'type' => $type,
            'showType' => $showType,
            'name' => $resource->displayTitle(),
            'composed' => $showType ? $compose->withoutType($resource) : $compose($resource),
            'artist' => $this->creatorNames($resource),
            'date' => $date,
            'year' => preg_match('/\d{4}/', $date, $m) ? $m[0] : $date,
            'medium' => $this->literal($resource, 'dcterms:medium'),
        ];
    }

    /**
     * A thumbnail for an Event card, taken from the media of a Document
     * connected to the Event (Event <- Document via dcterms:relation). One image
     * is chosen at random across all qualifying media so the card image varies
     * between requests. Returns '' when no related Document carries an image.
     *
     * $size is an Omeka thumbnail type ('square', 'medium', 'large'); the Event
     * hero asks for 'large', cards keep 'medium'.
     */
    public function eventThumbnail(AbstractResourceEntityRepresentation $event, $size = 'medium')
    {
        $thumbs = [];
        foreach ($this->relatedByTemplate([$event], self::TPL_DOCUMENT) as $document) {
            foreach ($document->media() as $media) {
                if ($media->hasThumbnails()) {
                    $thumbs[] = $media->thumbnailUrl($size);
                }
            }
        }
        return $thumbs ? $thumbs[array_rand($thumbs)] : '';
    }

    // ---- low-level helpers -------------------------------------------------

    /**
     * Tiles for one Document/Photograph. Shared by galleryTiles() and
     * mediaTiles() so the video/multi-media caption rules stay in one place.
     *
     * @return array[]
     */
    protected function tilesForSource(AbstractResourceEntityRepresentation $source)
    {
        $caption = $this->getView()->ComposeResourceTitle($source);

        if ($this->isVideo($source)) {
            $embed = $this->youtubeEmbed($this->uriValue($source, 'bibo:uri'));
            if (!$embed) {
                return [];
            }
            return [[
                'kind' => 'video',
                'thumb' => $source->thumbnailDisplayUrl('large')
                    ?: $source->thumbnailDisplayUrl('medium'),
                'full' => null,
                'embed' => $embed,
                'caption' => $caption,
            ]];
        }

        $imageMedia = [];
        foreach ($source->media() as $media) {
            if ($media->hasThumbnails()) {
                $imageMedia[] = $media;
            }
        }
        $multi = count($imageMedia) > 1;

        $tiles = [];
        foreach ($imageMedia as $media) {
            $mediaCaption = $caption;
            if ($multi) {
                $title = trim((string) $media->displayTitle(''));
                if ($title !== '') {
                    $mediaCaption = $caption === '' ? $title : $caption . ', ' . $title;
                }
            }
            $tiles[] = [
                'kind' => 'image',
                'thumb' => $media->thumbnailUrl('large'),
                'full' => $media->originalUrl() ?: $media->thumbnailUrl('large'),
                'embed' => null,
                'caption' => $mediaCaption,
            ];
        }
        return $tiles;
    }

    /**
     * Items of a template that reference $targetId through one property, scoped
     * to the current site. Memoized.
     *
     * @return AbstractResourceEntityRepresentation[]
     */
    protected function subjects($targetId, $templateId, $propertyId)
    {
        $key = $targetId . '-' . $templateId . '-' . $propertyId;
        if (isset($this->subjectCache[$key])) {
            return $this->subjectCache[$key];
        }
        $query = [
            'property' => [[
                'property' => $propertyId,
                'type' => 'res',
                'text' => $targetId,
            ]],
            'resource_template_id' => $templateId,
        ];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        $resources = $this->api->search('items', $query)->getContent();
        $this->subjectCache[$key] = $resources;
        return $resources;
    }

    /**
     * As subjects(), but matching ANY of several properties in a single search
     * (Omeka joins consecutive property rows with OR when they carry
     * joiner => 'or'). One query instead of one per property. Memoized.
     *
     * @param int[] $propertyIds
     * @return AbstractResourceEntityRepresentation[]
     */
    protected function subjectsAny($targetId, $templateId, array $propertyIds)
    {
        $key = $targetId . '-' . $templateId . '-any:' . implode(',', $propertyIds);
        if (isset($this->subjectCache[$key])) {
            return $this->subjectCache[$key];
        }
        $property = [];
        foreach (array_values($propertyIds) as $i => $propertyId) {
            $row = [
                'property' => $propertyId,
                'type' => 'res',
                'text' => $targetId,
            ];
            if ($i > 0) {
                $row['joiner'] = 'or';
            }
            $property[] = $row;
        }
        $query = [
            'property' => $property,
            'resource_template_id' => $templateId,
        ];
        if ($this->siteId) {
            $query['site_id'] = $this->siteId;
        }
        $resources = $this->api->search('items', $query)->getContent();
        $this->subjectCache[$key] = $resources;
        return $resources;
    }

    /**
     * Resources sorted by display title with ComposeResourceTitle::nameSortKey()
     * (Hebrew first, then the rest by code point, untitled last), ties by id.
     *
     * @param AbstractResourceEntityRepresentation[] $resources
     * @return AbstractResourceEntityRepresentation[] Re-indexed from 0.
     */
    protected function sortByName(array $resources)
    {
        $compose = $this->getView()->plugin('ComposeResourceTitle');
        $rows = [];
        foreach ($resources as $resource) {
            $rows[] = array_merge(
                $compose->nameSortKey(trim((string) $resource->displayTitle())),
                [$resource->id(), $resource]
            );
        }
        usort($rows, function ($a, $b) {
            return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]];
        });
        return array_map(function ($row) {
            return $row[3];
        }, $rows);
    }

    protected function templateId(AbstractResourceEntityRepresentation $resource)
    {
        $template = $resource->resourceTemplate();
        return $template ? $template->id() : null;
    }

    /**
     * First literal value of a property as a trimmed string, or '' if none.
     */
    protected function literal(AbstractResourceEntityRepresentation $resource, $term)
    {
        $value = $resource->value($term);
        return $value ? trim((string) $value) : '';
    }

    /**
     * Comma-joined display titles of ceramic:creator value-resources, or ''.
     */
    protected function creatorNames(AbstractResourceEntityRepresentation $resource)
    {
        $names = [];
        foreach ((array) $resource->value('ceramic:creator', ['all' => true]) as $value) {
            $linked = $value->valueResource();
            if ($linked) {
                $names[] = $linked->displayTitle();
            }
        }
        return implode(', ', $names);
    }

    protected function isVideo(AbstractResourceEntityRepresentation $resource)
    {
        $type = $resource->value('dcterms:type');
        return $type && trim((string) $type) === self::VIDEO_TYPE;
    }

    /**
     * URI string of the first value of $term, or '' if none.
     */
    protected function uriValue(AbstractResourceEntityRepresentation $resource, $term)
    {
        $value = $resource->value($term);
        if (!$value) {
            return '';
        }
        $uri = $value->uri();
        return (string) ($uri !== null && $uri !== '' ? $uri : $value->value());
    }

    /**
     * Build a YouTube embed URL from a watch / youtu.be / embed link, or '' if
     * the URL is not recognizably YouTube.
     */
    protected function youtubeEmbed($url)
    {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }
        $id = '';
        if (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|v/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m)) {
            $id = $m[1];
        }
        return $id === '' ? '' : 'https://www.youtube.com/embed/' . $id;
    }

    /**
     * The one role that names a Person in a short type label (the home page's
     * "Selected items" captions, via ComposeResourceTitle::typeName()).
     *
     * Collects the roles (ROLE_PROPS) under which any Event credits the
     * Person. One role: that role. Several: creator (501) if among them, else
     * curator (502), else the first of the role labels sorted ascending. No
     * role, or not a Person: ''.
     *
     * Costs one id-only, limit-1 query per role property, plus one Event read
     * for the first label of the request; labels are memoized per property.
     *
     * @return string
     */
    public function personRoleLabel(AbstractResourceEntityRepresentation $person)
    {
        if ($this->templateId($person) !== self::TPL_PERSON) {
            return '';
        }
        $labels = [];
        foreach (self::ROLE_PROPS as $pid) {
            $query = [
                'property' => [[
                    'property' => $pid,
                    'type' => 'res',
                    'text' => $person->id(),
                ]],
                'resource_template_id' => self::TPL_EVENT,
                'limit' => 1,
                'return_scalar' => 'id',
            ];
            if ($this->siteId) {
                $query['site_id'] = $this->siteId;
            }
            $ids = $this->api->search('items', $query)->getContent();
            if (!$ids) {
                continue;
            }
            if (!array_key_exists($pid, $this->roleLabelCache)) {
                $event = $this->api->read('items', (int) reset($ids))->getContent();
                $this->roleLabelCache[$pid] = $this->roleHeading($event, $pid);
            }
            if ($this->roleLabelCache[$pid] !== '') {
                $labels[$pid] = $this->roleLabelCache[$pid];
            }
        }
        if (!$labels) {
            return '';
        }
        if (count($labels) === 1) {
            return reset($labels);
        }
        foreach ([self::PROP_CREATOR, self::PROP_CURATOR] as $preferred) {
            if (isset($labels[$preferred])) {
                return $labels[$preferred];
            }
        }
        $sorted = array_values($labels);
        sort($sorted, SORT_STRING);
        return $sorted[0];
    }

    /**
     * Label for a relationship (role) property, used as the events sub-heading.
     * Matches the pre-redesign behavior of subjectValues(): the role name is the
     * resource-template alternate label set on the Event template for that
     * property (already localized, e.g. "יוצר/ת"), falling back to the global
     * property label. NOT gettext — these labels are not in the message catalog.
     */
    protected function roleHeading(AbstractResourceEntityRepresentation $event, $propertyId)
    {
        try {
            $template = $event->resourceTemplate();
            if ($template) {
                $templateProperty = $template->resourceTemplateProperty($propertyId);
                if ($templateProperty && $templateProperty->alternateLabel()) {
                    return (string) $templateProperty->alternateLabel();
                }
            }
        } catch (\Exception $e) {
            // fall through to the global property label
        }
        try {
            return (string) $this->api->read('properties', ['id' => $propertyId])
                ->getContent()->label();
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * Sort resources by dcterms:date ascending; undated entries sort last by
     * title. Mirrors the ordering used by linked-resources-sorted.phtml.
     */
    protected function sortByDate(array &$resources)
    {
        usort($resources, function ($a, $b) {
            $da = $this->dateKey($a);
            $db = $this->dateKey($b);
            if ($da === null && $db === null) {
                return strcmp($a->displayTitle(), $b->displayTitle());
            }
            if ($da === null) {
                return 1;
            }
            if ($db === null) {
                return -1;
            }
            return $da <=> $db;
        });
    }

    /**
     * @return int|null Sortable timestamp, or null when undated/unparseable.
     */
    protected function dateKey(AbstractResourceEntityRepresentation $resource)
    {
        $value = $resource->value('dcterms:date');
        if (!$value) {
            return null;
        }
        $string = trim((string) $value);
        if ($string === '') {
            return null;
        }
        if (preg_match('/^\d{4}$/', $string)) {
            return mktime(0, 0, 0, 1, 1, (int) $string);
        }
        $timestamp = strtotime($string);
        return $timestamp === false ? null : $timestamp;
    }
}
