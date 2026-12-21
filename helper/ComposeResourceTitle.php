<?php
namespace OmekaTheme\Helper;

use Laminas\View\Helper\AbstractHelper;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;

/**
 * Compose a display title for a resource according to the project's
 * per-type title rules (see designs/home-page-plan.md section 4).
 *
 * Parts are joined with ", ", skipping empty parts.
 *
 * People (17) / Organizations (18) -> their own title.
 * Events (16)                      -> event title (creators, solo/group, org, year).
 * Documents (15)                   -> document type + the related event/org/person.
 *
 * The graph is Event-centric and matches the traversal rules used by
 * SecondDegreeResources and view/common/resource-page-block-layout/linked-resources.phtml:
 *   - Event -> Organization via dcterms:relation (13)
 *   - Event -> Person       via ceramic:creator (501) [participant count uses 501 only]
 *   - Document/Photograph -> Event/Org/Person via dcterms:relation (13)
 */
class ComposeResourceTitle extends AbstractHelper
{
    const TPL_DOCUMENT = 15;
    const TPL_EVENT = 16;
    const TPL_PERSON = 17;
    const TPL_ORGANIZATION = 18;
    const TPL_PHOTOGRAPH = 20;

    const PROP_RELATION = 13; // dcterms:relation

    const SOLO_SHOW = 'תערוכת יחיד';
    const GROUP_SHOW = 'תערוכה קבוצתית';

    /**
     * Per-request memo caches, keyed by "<resourceName>:<id>" (plus the
     * property term where relevant).
     *
     * The helper instance is shared for the whole request, and every read here
     * is of immutable metadata, so the same resource is only ever resolved
     * once. This matters because a resource reached a second time normally
     * arrives as a *different* representation object - the Event behind two
     * Documents, say - and each object rebuilds its own values() array, paying
     * the property lookups and linked-resource hydrations again
     * (optimization.md 2.4).
     *
     * @var array
     */
    protected $partsCache = [];

    /** @var array */
    protected $templateCache = [];

    /** @var array */
    protected $literalCache = [];

    /** @var array */
    protected $resourceValueCache = [];

    /**
     * @param AbstractResourceEntityRepresentation $resource
     * @return string
     */
    public function __invoke(AbstractResourceEntityRepresentation $resource)
    {
        return $this->join($this->parts($resource));
    }

    /**
     * Build the ordered list of title parts for a resource.
     *
     * @return string[]
     */
    public function parts(AbstractResourceEntityRepresentation $resource)
    {
        $key = $this->cacheKey($resource);
        if (isset($this->partsCache[$key])) {
            return $this->partsCache[$key];
        }
        switch ($this->templateId($resource)) {
            case self::TPL_EVENT:
                $parts = $this->eventParts($resource);
                break;
            case self::TPL_DOCUMENT:
            case self::TPL_PHOTOGRAPH:
                $parts = $this->documentParts($resource);
                break;
            case self::TPL_PERSON:
            case self::TPL_ORGANIZATION:
            default:
                $parts = [$resource->displayTitle()];
        }
        return $this->partsCache[$key] = $parts;
    }

    /**
     * The composed title with its leading *type* part removed, for callers that
     * already display the type separately - the `.item-type-grid` chip printed
     * above the title on an archive-item card.
     *
     * @return string
     */
    public function withoutType(AbstractResourceEntityRepresentation $resource)
    {
        return $this->join($this->partsWithoutType($resource));
    }

    /**
     * parts() minus the leading type part.
     *
     * Only documentParts() prefixes a type. An Event, a Person and an
     * Organization all lead with their own title, so dropping the first part
     * there would lose the name itself - which is why this rule lives in the
     * helper and not at the call site. When a Document carries no dcterms:type
     * the leading part is '' and shifting it off changes nothing.
     *
     * @return string[]
     */
    public function partsWithoutType(AbstractResourceEntityRepresentation $resource)
    {
        $parts = $this->parts($resource);
        $template = $this->templateId($resource);
        if ($template === self::TPL_DOCUMENT || $template === self::TPL_PHOTOGRAPH) {
            array_shift($parts);
        }
        return $parts;
    }

    /**
     * Sort keys for many resources of one template without hydrating them: for
     * each id, the text withoutType() starts with.
     *
     * People, Organizations, Events: the resource's own title (an Event's
     * composed title leads with it). Documents and Photographs follow
     * documentParts(): the title of the first dcterms:relation (13) target when
     * that target is an Event, otherwise the Document's own title. Keep the two
     * in step.
     *
     * Two queries per call at most: the titles through the API (return_scalar),
     * and for Documents/Photographs one DQL read of their relation values,
     * which Omeka's visibility filters still apply to. Values come in id order,
     * the order representations list them in, so the first row per Document is
     * the one firstRelatedResource() picks.
     *
     * @param int[] $ids
     * @return array id => key ('' when there is no title)
     */
    public function sortKeys(array $ids, $templateId)
    {
        if (!$ids) {
            return [];
        }
        $titles = $this->getView()->api()
            ->search('items', ['id' => $ids, 'return_scalar' => 'title'])
            ->getContent();
        $keys = [];
        foreach ($ids as $id) {
            $keys[$id] = isset($titles[$id]) ? trim((string) $titles[$id]) : '';
        }
        if ((int) $templateId !== self::TPL_DOCUMENT && (int) $templateId !== self::TPL_PHOTOGRAPH) {
            return $keys;
        }
        $em = $this->getView()->api()->read('vocabularies', 1)->getContent()
            ->getServiceLocator()->get('Omeka\EntityManager');
        $dql = 'SELECT IDENTITY(v.resource) AS rid, IDENTITY(vr.resourceTemplate) AS tpl, vr.title AS title'
            . ' FROM Omeka\Entity\Value v JOIN v.valueResource vr'
            . ' WHERE v.property = :prop AND v.resource IN (:ids)'
            . ' ORDER BY v.id ASC';
        $seen = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = $em->createQuery($dql)
                ->setParameter('prop', self::PROP_RELATION)
                ->setParameter('ids', $chunk)
                ->getArrayResult();
            foreach ($rows as $row) {
                $rid = (int) $row['rid'];
                if (isset($seen[$rid])) {
                    continue;
                }
                $seen[$rid] = true;
                if ((int) $row['tpl'] === self::TPL_EVENT) {
                    $keys[$rid] = trim((string) $row['title']);
                }
            }
        }
        return $keys;
    }

    /**
     * Short type name shown ahead of a title as a separate `.type-tag` - see
     * tagged(), which pairs it with withoutType() so a Document's type is not
     * printed twice.
     *
     * Organization (18), Event (16), Document (15), Photograph (20): the
     * resource's own dcterms:type. Person (17): the role it holds in Events,
     * from ItemRelations::personRoleLabel(). Anything else, or no value: ''.
     *
     * @return string
     */
    public function typeName(AbstractResourceEntityRepresentation $resource)
    {
        switch ($this->templateId($resource)) {
            case self::TPL_ORGANIZATION:
            case self::TPL_EVENT:
            case self::TPL_DOCUMENT:
            case self::TPL_PHOTOGRAPH:
                return $this->literal($resource, 'dcterms:type');
            case self::TPL_PERSON:
                return $this->getView()->ItemRelations()->personRoleLabel($resource);
            default:
                return '';
        }
    }

    /**
     * The type-tagged caption, as escaped HTML: typeName() in an orange
     * `<span class="type-tag">`, two spaces, then withoutType(). Used by the
     * home page's "Selected items" masonry and by the search-results cards, so
     * both label a thumbnail the same way. The second space is a no-break space
     * so the pair does not collapse. A resource with no type name gets the
     * title alone.
     *
     * @return string HTML
     */
    public function tagged(AbstractResourceEntityRepresentation $resource)
    {
        $escape = $this->getView()->plugin('escapeHtml');
        return $this->typeTag($resource) . $escape($this->withoutType($resource));
    }

    /**
     * The same type tag in front of the resource's plain display title, as
     * escaped HTML: the list-view title of a search-results card, where the
     * list's own date/medium columns carry what the composed title would add.
     *
     * @return string HTML
     */
    public function taggedName(AbstractResourceEntityRepresentation $resource)
    {
        $escape = $this->getView()->plugin('escapeHtml');
        return $this->typeTag($resource) . $escape($resource->displayTitle());
    }

    /**
     * A title whose parts are links, as escaped HTML, or null when the
     * resource has no such form (anything but an Event). Shown on a
     * search-results card instead of tagged() / taggedName(), in both views.
     *
     * Event (16): the type tag, then "<title>, <year>, <participants>": the
     * title links to the Event, each participant to their own page.
     * Participants are every Agent ItemRelations::creatorGroups() returns, all
     * role properties merged into one list without role labels, each Agent
     * once, sorted by name (nameSortKey()), separated by a space; the spaces
     * inside a name are no-break spaces so a name never wraps. The year is the first four
     * digits of dcterms:date (the raw value when it has none). Empty parts
     * are dropped with their comma.
     *
     * @return string|null HTML
     */
    public function linkedTitle(AbstractResourceEntityRepresentation $resource)
    {
        if ($this->templateId($resource) !== self::TPL_EVENT) {
            return null;
        }
        $escape = $this->getView()->plugin('escapeHtml');
        $link = function (AbstractResourceEntityRepresentation $target, $text) use ($escape) {
            return '<a href="' . $escape($target->url()) . '">' . $text . '</a>';
        };
        $date = $this->literal($resource, 'dcterms:date');
        $year = preg_match('/\d{4}/', $date, $m) ? $m[0] : $date;
        $agents = [];
        foreach ($this->getView()->ItemRelations()->creatorGroups($resource) as $group) {
            foreach ($group['agents'] as $agent) {
                $name = trim((string) $agent->displayTitle());
                if ($name !== '') {
                    $agents[$agent->id()] = array_merge($this->nameSortKey($name), [$agent->id(), $agent, $name]);
                }
            }
        }
        usort($agents, function ($a, $b) {
            return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]];
        });
        $names = [];
        foreach ($agents as $row) {
            $names[] = $link($row[3], str_replace(' ', '&nbsp;', $escape($row[4])));
        }
        $parts = [$link($resource, $escape($resource->displayTitle()))];
        if ($year !== '') {
            $parts[] = $escape($year);
        }
        if ($names) {
            $parts[] = implode(' ', $names);
        }
        return $this->typeTag($resource) . implode(', ', $parts);
    }

    /**
     * The key a title or name sorts by, as [group, key]: leading punctuation
     * (quotes, brackets) dropped and lower-cased; group 0 when it starts with
     * a Hebrew letter, 1 for anything else, 2 when nothing is left. Compare
     * the pairs with <=>: Hebrew first, then the rest by code point, empty
     * last. The one copy of the rule, used by FacetedSearch::sortSection()
     * and linkedTitle().
     *
     * @return array [int $group, string $key]
     */
    public function nameSortKey($text)
    {
        $key = preg_replace('/^[^\p{L}\p{N}]+/u', '', (string) $text);
        $key = mb_strtolower($key, 'UTF-8');
        $group = $key === '' ? 2 : (preg_match('/^\p{Hebrew}/u', $key) ? 0 : 1);
        return [$group, $key];
    }

    /**
     * typeName() in an orange `<span class="type-tag">` followed by two spaces
     * (a no-break space, then a space, so they do not collapse), or '' when the
     * resource has no type name. The one copy of the tag, for tagged(),
     * taggedName() and linkedTitle().
     *
     * @return string HTML
     */
    protected function typeTag(AbstractResourceEntityRepresentation $resource)
    {
        $typeName = $this->typeName($resource);
        if ($typeName === '') {
            return '';
        }
        $escape = $this->getView()->plugin('escapeHtml');
        return '<span class="type-tag">' . $escape($typeName) . '</span>&nbsp; ';
    }

    /**
     * @return string[]
     */
    protected function eventParts(AbstractResourceEntityRepresentation $event)
    {
        $creators = $this->resourceValues($event, 'ceramic:creator');
        $n = count($creators);
        $org = $this->relatedTitle($event, self::TPL_ORGANIZATION);
        $year = $this->literal($event, 'dcterms:date');
        $title = $event->displayTitle();

        if ($n === 1) {
            return [$title, $creators[0]->displayTitle(), self::SOLO_SHOW, $org, $year];
        }
        if ($n === 2) {
            return [$title, $creators[0]->displayTitle(), $creators[1]->displayTitle(), $org, $year];
        }
        if ($n >= 3) {
            return [$title, self::GROUP_SHOW, $org, $year];
        }
        // No creators recorded.
        return [$title, $org, $year];
    }

    /**
     * @return string[]
     */
    protected function documentParts(AbstractResourceEntityRepresentation $doc)
    {
        $docType = $this->literal($doc, 'dcterms:type');
        $rel = $this->firstRelatedResource($doc);
        $relTemplate = $rel ? $this->templateId($rel) : null;

        if ($relTemplate === self::TPL_EVENT) {
            // Through parts(), not eventParts(), so an Event shared by several
            // Documents is composed once per request.
            return array_merge([$docType], $this->parts($rel));
        }
        if ($relTemplate === self::TPL_ORGANIZATION || $relTemplate === self::TPL_PERSON) {
            return [$docType, $doc->displayTitle(), $rel->displayTitle(), $this->literal($doc, 'dcterms:date')];
        }
        return [$docType, $doc->displayTitle(), $this->literal($doc, 'dcterms:date')];
    }

    /**
     * Join non-empty, trimmed parts with ", ".
     *
     * @param string[] $parts
     * @return string
     */
    protected function join(array $parts)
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

    /** Memo key for a resource: unique per entity within the request. */
    protected function cacheKey(AbstractResourceEntityRepresentation $resource)
    {
        return $resource->resourceName() . ':' . $resource->id();
    }

    protected function templateId(AbstractResourceEntityRepresentation $resource)
    {
        $key = $this->cacheKey($resource);
        if (!array_key_exists($key, $this->templateCache)) {
            $template = $resource->resourceTemplate();
            $this->templateCache[$key] = $template ? $template->id() : null;
        }
        return $this->templateCache[$key];
    }

    /**
     * First literal value of a property as a string, or '' if none.
     */
    protected function literal(AbstractResourceEntityRepresentation $resource, $term)
    {
        $key = $this->cacheKey($resource) . '|' . $term;
        if (!array_key_exists($key, $this->literalCache)) {
            $value = $resource->value($term);
            $this->literalCache[$key] = $value ? trim((string) $value) : '';
        }
        return $this->literalCache[$key];
    }

    /**
     * Linked resource values of a property (the value resources only).
     *
     * @return AbstractResourceEntityRepresentation[]
     */
    protected function resourceValues(AbstractResourceEntityRepresentation $resource, $term)
    {
        $key = $this->cacheKey($resource) . '|' . $term;
        if (isset($this->resourceValueCache[$key])) {
            return $this->resourceValueCache[$key];
        }
        $resources = [];
        foreach ((array) $resource->value($term, ['all' => true]) as $value) {
            $linked = $value->valueResource();
            if ($linked) {
                $resources[] = $linked;
            }
        }
        return $this->resourceValueCache[$key] = $resources;
    }

    /**
     * First resource linked via dcterms:relation (13), any template.
     */
    protected function firstRelatedResource(AbstractResourceEntityRepresentation $resource)
    {
        $related = $this->resourceValues($resource, 'dcterms:relation');
        return $related ? $related[0] : null;
    }

    /**
     * Display title of the first dcterms:relation target matching a template, or ''.
     */
    protected function relatedTitle(AbstractResourceEntityRepresentation $resource, $templateId)
    {
        foreach ($this->resourceValues($resource, 'dcterms:relation') as $linked) {
            if ($this->templateId($linked) === $templateId) {
                return $linked->displayTitle();
            }
        }
        return '';
    }
}
