<?php

declare(strict_types=1);

namespace Valantic\ElasticaBridgeBundle\Document;

use Pimcore\Model\Element\AbstractElement;

/**
 * Opt-in interface for documents that need additional Elasticsearch params. Only `routing` is supported, as it is
 * the only param that is applied consistently when populating an index (bulk API) and when refreshing a single
 * element. It is applied when indexing, looking up and deleting the document. Any other param, e.g. `pipeline`,
 * makes the bundle throw an `\InvalidArgumentException`.
 *
 * The `routing` value must not change during the lifetime of an element. If it does (e.g. a variant is moved to
 * another parent), a copy of the document stays behind under the previous routing, as a document is only found with
 * its current routing. Therefore, whenever a single element is refreshed, a `delete_by_query` by ID without routing
 * removes such stale copies: before inserting the document, after deleting it, and when it is not indexed at all.
 *
 * Mind the overhead: `delete_by_query` searches all shards and the bundle cannot tell whether the routing changed.
 * So every refresh of an element that has routing, except an update of an already indexed document, costs one
 * additional cluster-wide request. This includes new elements and bulk imports. It does not apply to documents
 * without routing or to populating an index.
 *
 * @template TElement of AbstractElement
 *
 * @extends DocumentInterface<TElement>
 */
interface ParamsAwareInterface extends DocumentInterface
{
    /**
     * The additional Elasticsearch params for the given element, keyed by param name. Only `routing` is supported.
     * When the element was deleted, it is only a skeleton with its ID, parent ID and type set.
     *
     * @param TElement $element
     *
     * @return array<string,mixed>
     */
    public function getParams(AbstractElement $element): array;
}
