<?php
namespace OmekaTheme\Helper;

use Laminas\View\Helper\AbstractHelper;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;

/**
 * The site's content types, keyed by resource template id, and the label a
 * resource is shown under.
 *
 * TYPES is the single source of truth for every type label and for the
 * site-wide display order (CLAUDE.md, "Content type order"). It feeds:
 *   - the .item-parent-bar back-link ("חזרה אל: אירועים, שבילי יער"), via
 *     __invoke();
 *   - the item-page .hero-label, via single() (the singular form);
 *   - the header search panel, the home page and the search drawer's type
 *     checkboxes, via contentTypes().
 * No call site may hard-code a type label or write the types out itself.
 *
 * Photographs (20) have a label but are not browsable: contentTypes() leaves
 * them out.
 */
class ResourceTypeLabel extends AbstractHelper
{
    /**
     * Template id => ['label', 'single', 'desc', 'browsable']. Key order is the
     * display order: Organizations, Events, People, Media. `single` is the
     * singular form, the item page's hero label (People stay א.נשים). `desc`
     * is the one-line description printed under a type link in the search
     * panel.
     */
    const TYPES = [
        18 => ['label' => 'ארגונים', 'single' => 'ארגון', 'desc' => 'גלריות, מוזיאונים, עמותות, מפעלים...', 'browsable' => true],
        16 => ['label' => 'אירועים', 'single' => 'אירוע', 'desc' => 'תערוכות, ימי עיון...', 'browsable' => true],
        17 => ['label' => 'א.נשים', 'single' => 'א.נשים', 'desc' => 'אמנים.יות, מעצבים.ות, אוצרים.ות...', 'browsable' => true],
        15 => ['label' => 'מדיה', 'single' => 'מדיה', 'desc' => 'מסמכים, קטלוגים, דימויים...', 'browsable' => true],
        20 => ['label' => 'צילומים', 'single' => 'צילום', 'desc' => '', 'browsable' => false],
    ];

    /**
     * The browsable content types, template id => entry, in display order.
     * Call as $this->plugin('ResourceTypeLabel')->contentTypes().
     */
    public function contentTypes(): array
    {
        return array_filter(self::TYPES, function ($type) {
            return $type['browsable'];
        });
    }

    /**
     * @return string|null The label, or null when the template has none, so a
     *     caller can fall back to printing the bare title.
     */
    public function __invoke(AbstractResourceEntityRepresentation $resource)
    {
        $type = $this->type($resource);
        return $type ? $type['label'] : null;
    }

    /**
     * The singular label, the item page's .hero-label: ארגון, אירוע, א.נשים,
     * מדיה, צילום. Call as $this->plugin('ResourceTypeLabel')->single($item).
     *
     * @return string|null Null when the template has none.
     */
    public function single(AbstractResourceEntityRepresentation $resource)
    {
        $type = $this->type($resource);
        return $type ? $type['single'] : null;
    }

    private function type(AbstractResourceEntityRepresentation $resource)
    {
        $template = $resource->resourceTemplate();
        $id = $template ? $template->id() : null;
        return ($id !== null && isset(self::TYPES[$id])) ? self::TYPES[$id] : null;
    }
}
