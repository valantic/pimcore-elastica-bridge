<?php

declare(strict_types=1);

namespace Valantic\ElasticaBridgeBundle\Service;

use Elastica\Document;
use Pimcore\Model\Element\AbstractElement;
use Valantic\ElasticaBridgeBundle\Document\DocumentInterface;
use Valantic\ElasticaBridgeBundle\Document\ParamsAwareInterface;
use Valantic\ElasticaBridgeBundle\Document\TenantAwareInterface as DocumentTenantAwareInterface;
use Valantic\ElasticaBridgeBundle\Index\IndexInterface;
use Valantic\ElasticaBridgeBundle\Index\TenantAwareInterface as IndexTenantAwareInterfaceAlias;

class DocumentHelper
{
    /**
     * The only supported params. They are valid for index, lookup (get) and delete requests alike.
     * Other params, e.g. `pipeline`, are not supported, as the bulk API used when populating an index silently
     * drops them, so the same element would be indexed differently depending on the code path.
     */
    private const array SUPPORTED_PARAM_KEYS = ['routing'];

    /**
     * Creates an Elastica document based on an DocumentInterface.
     *
     * @internal
     *
     * @param DocumentInterface<AbstractElement> $document
     * @param array<string,mixed>|null $params the already resolved params, see getParams(); resolved if omitted
     */
    public function elementToDocument(
        DocumentInterface $document,
        AbstractElement $dataObject,
        ?array $params = null,
    ): Document {
        $elasticaDocument = new Document(
            $document::getElasticsearchId($dataObject),
            array_merge($document->getNormalized($dataObject), [
                DocumentInterface::META_TYPE => $document->getType(),
                DocumentInterface::META_SUB_TYPE => $document->getSubType(),
                DocumentInterface::META_ID => $dataObject->getId(),
            ]),
        );

        foreach ($params ?? $this->getParams($document, $dataObject) as $key => $value) {
            $elasticaDocument->setParam($key, $value);
        }

        return $elasticaDocument;
    }

    /**
     * Returns the additional Elasticsearch params of a document (if it provides any).
     * Empty values (e.g. `null`, `''`, `'0'`) are dropped, as Elastica ignores them when indexing, so that
     * indexing, looking up and deleting always use the same params.
     *
     * @param DocumentInterface<AbstractElement> $document
     *
     * @return array<string,mixed>
     *
     * @throws \InvalidArgumentException if the document returns a param that is not supported
     */
    public function getParams(
        DocumentInterface $document,
        AbstractElement $dataObject,
    ): array {
        if (!$document instanceof ParamsAwareInterface) {
            return [];
        }

        $params = $document->getParams($dataObject);
        $unsupportedKeys = array_diff(array_keys($params), self::SUPPORTED_PARAM_KEYS);

        if ($unsupportedKeys !== []) {
            throw new \InvalidArgumentException(sprintf(
                'Unsupported param(s) %s returned by %s::getParams(). Only %s supported.',
                implode(', ', $unsupportedKeys),
                $document::class,
                implode(', ', self::SUPPORTED_PARAM_KEYS),
            ));
        }

        return array_filter($params, static fn ($value): bool => (bool) $value);
    }

    /**
     * Set the tenant (if needed) on the Document based on the Index tenant.
     *
     * @param DocumentInterface<AbstractElement> $document
     */
    public function setTenantIfNeeded(
        DocumentInterface $document,
        IndexInterface $index,
    ): void {
        if (
            $index instanceof IndexTenantAwareInterfaceAlias
            && $document instanceof DocumentTenantAwareInterface
        ) {
            $document->setTenant($index->getTenant());
        }
    }

    /**
     * Reset the tenant (if needed) on the Document based on the Index tenant.
     *
     * @param DocumentInterface<AbstractElement> $document
     */
    public function resetTenantIfNeeded(
        DocumentInterface $document,
        IndexInterface $index,
    ): void {
        if (
            $index instanceof IndexTenantAwareInterfaceAlias
            && $document instanceof DocumentTenantAwareInterface
        ) {
            $document->resetTenant();
        }
    }
}
