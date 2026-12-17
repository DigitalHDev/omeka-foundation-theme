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
 *   - the item-page .hero-label and the .item-parent-bar back-link
 *     ("חזרה אל: אירועים, שבילי יער"), via __invoke();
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
     * Template id => ['label', 'desc', 'browsable']. Key order is the display
     * order: Organizations, Events, People, Media. `desc` is the one-line
     * description printed under a type link in the search panel.
     */
    const TYPES = [
        18 => ['label' => 'ארגונים', 'desc' => 'גלריות, מוזיאונים, עמותות, מפעלים...', 'browsable' => true],
        16 => ['label' => 'אירועים', 'desc' => 'תערוכות, ימי עיון...', 'browsable' => true],
        17 => ['label' => 'א.נשים', 'desc' => 'אמנים.יות, מעצבים.ות, אוצרים.ות...', 'browsable' => true],
        15 => ['label' => 'מדיה', 'desc' => 'מסמכים, קטלוגים, דימויים...', 'browsable' => true],
        20 => ['label' => 'צילומים', 'desc' => '', 'browsable' => false],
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
        $template = $resource->resourceTemplate();
        $id = $template ? $template->id() : null;
        if ($id === null || !isset(self::TYPES[$id])) {
            return null;
        }
        return self::TYPES[$id]['label'];
    }
}
