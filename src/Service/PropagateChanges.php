<?php

declare(strict_types=1);

namespace Valantic\ElasticaBridgeBundle\Service;

use Elastica\Exception\NotFoundException;
use Elastica\Index;
use Elastica\Query\Ids;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Element\AbstractElement;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Valantic\ElasticaBridgeBundle\Document\DocumentInterface;
use Valantic\ElasticaBridgeBundle\Enum\ElementInIndexOperation;
use Valantic\ElasticaBridgeBundle\Index\IndexInterface;
use Valantic\ElasticaBridgeBundle\Messenger\Message\RefreshElementInIndex;
use Valantic\ElasticaBridgeBundle\Model\Event\ElasticaBridgeEvents;
use Valantic\ElasticaBridgeBundle\Model\Event\RefreshedElementEvent;
use Valantic\ElasticaBridgeBundle\Model\Event\RefreshedElementInIndexEvent;
use Valantic\ElasticaBridgeBundle\Repository\IndexRepository;

class PropagateChanges
{
    private const string OPTION_CONFLICTS = 'conflicts';

    private const string CONFLICTS_PROCEED = 'proceed';

    private static bool $isPropagationStopped = false;

    public function __construct(
        private readonly IndexRepository $indexRepository,
        private readonly DocumentHelper $documentHelper,
        private readonly MessageBusInterface $messageBus,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public static function stopPropagation(): void
    {
        self::$isPropagationStopped = true;
    }

    /**
     * Whenever an event occurs, a decision needs to be made:
     * 1. Which indices might need to be updated?
     * 2. Does the element need to be in Elasticsearch or not?
     * 3. Are there Elasticsearch documents to be created/updated or deleted?
     */
    public function handle(AbstractElement $element): void
    {
        $indices = $this->matchingIndicesForElement($this->indexRepository->flattenedAll(), $element);

        $event = new RefreshedElementEvent($element, $indices);

        if (!self::$isPropagationStopped) {
            $this->eventDispatcher->dispatch($event, ElasticaBridgeEvents::PRE_REFRESH_ELEMENT);
        }

        foreach ($indices as $index) {
            $this->messageBus->dispatch(
                new RefreshElementInIndex(
                    $element,
                    $index->getName(),
                    self::$isPropagationStopped || $event->isPropagationStopped(),
                ),
            );
        }

        if (!self::$isPropagationStopped && !$event->isPropagationStopped()) {
            $this->eventDispatcher->dispatch($event, ElasticaBridgeEvents::POST_REFRESH_ELEMENT);
        }
    }

    public function handleIndex(
        AbstractElement $element,
        IndexInterface $index,
        ?Index $elasticaIndex = null,
    ): void {
        $this->doHandleIndex($element, $index, $elasticaIndex ?? $index->getElasticaIndex());
    }

    private function doHandleIndex(
        AbstractElement $element,
        IndexInterface $index,
        Index $elasticaIndex,
    ): void {
        // TODO: actually use $elasticaIndex
        $document = $index->findDocumentInstanceByPimcore($element);

        if (!$document instanceof DocumentInterface) {
            return;
        }

        $this->documentHelper->setTenantIfNeeded($document, $index);

        if (
            !in_array($document::class, $index->subscribedDocuments(), true)
            || ($element->getType() === AbstractObject::OBJECT_TYPE_VARIANT && !$document->treatObjectVariantsAsDocuments())
        ) {
            $this->documentHelper->resetTenantIfNeeded($document, $index);

            return;
        }

        $params = $this->documentHelper->getParams($document, $element);

        $isPresent = $this->isIdInIndex($document::getElasticsearchId($element), $elasticaIndex, $params);
        $shouldIndex = $document->shouldIndex($element);

        $operation = match (true) {
            !$isPresent && $shouldIndex => ElementInIndexOperation::INSERT,
            $isPresent && $shouldIndex => ElementInIndexOperation::UPDATE,
            $isPresent && !$shouldIndex => ElementInIndexOperation::DELETE,
            default => ElementInIndexOperation::NOTHING,
        };

        $event = new RefreshedElementInIndexEvent($element, $index, $elasticaIndex, $operation);

        if (!self::$isPropagationStopped) {
            $this->eventDispatcher->dispatch($event, ElasticaBridgeEvents::PRE_REFRESH_ELEMENT_IN_INDEX);
        }

        match ($operation) {
            ElementInIndexOperation::INSERT => $this->addElementToIndex(
                $element,
                $elasticaIndex,
                $document,
                $params,
            ),
            ElementInIndexOperation::UPDATE => $this->updateElementInIndex(
                $element,
                $elasticaIndex,
                $document,
                $params,
            ),
            ElementInIndexOperation::DELETE => $this->deleteElementFromIndex(
                $element,
                $elasticaIndex,
                $document,
                $params,
            ),
            ElementInIndexOperation::NOTHING => $this->removeStaleRoutedCopies($element, $elasticaIndex, $document, $params),
        };

        if (!self::$isPropagationStopped && !$event->isPropagationStopped()) {
            $this->eventDispatcher->dispatch($event, ElasticaBridgeEvents::POST_REFRESH_ELEMENT_IN_INDEX);
        }

        $this->documentHelper->resetTenantIfNeeded($document, $index);
    }

    /**
     * @param DocumentInterface<AbstractElement> $document
     * @param array<string,mixed> $params
     */
    private function addElementToIndex(
        AbstractElement $element,
        Index $index,
        DocumentInterface $document,
        array $params,
    ): void {
        $this->removeStaleRoutedCopies($element, $index, $document, $params);

        $elasticaDocument = $this->documentHelper->elementToDocument($document, $element, $params);
        $index->addDocument($elasticaDocument);
    }

    /**
     * @param DocumentInterface<AbstractElement> $document
     * @param array<string,mixed> $params
     */
    private function updateElementInIndex(
        AbstractElement $element,
        Index $index,
        DocumentInterface $document,
        array $params,
    ): void {
        $elasticaDocument = $this->documentHelper->elementToDocument($document, $element, $params);
        // updateDocument() allows partial updates, hence the full replace here
        $index->addDocument($elasticaDocument);
    }

    /**
     * @param DocumentInterface<AbstractElement> $document
     * @param array<string,mixed> $params
     */
    private function deleteElementFromIndex(
        AbstractElement $element,
        Index $index,
        DocumentInterface $document,
        array $params,
    ): void {
        $elasticsearchId = $document::getElasticsearchId($element);
        $index->deleteById($elasticsearchId, $params);
        $this->removeStaleRoutedCopies($element, $index, $document, $params);
    }

    /**
     * A document is only found when it is looked up with its current routing. If the routing changed (e.g. a
     * variant was moved to another parent), the old document would stay behind in its previous shard, even if the
     * element is no longer indexed at all. A query without routing searches all shards, so it removes such a stale
     * copy. Without params there is no routing and thus no stale copy.
     *
     * @param DocumentInterface<AbstractElement> $document
     * @param array<string,mixed> $params
     */
    private function removeStaleRoutedCopies(
        AbstractElement $element,
        Index $index,
        DocumentInterface $document,
        array $params,
    ): void {
        if ($params === []) {
            return;
        }

        $index->deleteByQuery(
            new Ids([$document::getElasticsearchId($element)]),
            [self::OPTION_CONFLICTS => self::CONFLICTS_PROCEED],
        );
    }

    /**
     * Returns an array of indices that could contain $element.
     *
     * @param \Generator<string,IndexInterface,void,void> $indices
     *
     * @return IndexInterface[]
     */
    private function matchingIndicesForElement(
        \Generator $indices,
        AbstractElement $element,
    ): array {
        $matching = [];

        foreach ($indices as $index) {
            /** @var IndexInterface $index */
            if ($index->isElementAllowedInIndex($element)) {
                $matching[] = $index;
            }
        }

        return $matching;
    }

    /**
     * Checks whether a given ID is in an index.
     *
     * @param array<string,mixed> $options
     */
    private function isIdInIndex(string $id, Index $index, array $options = []): bool
    {
        try {
            $index->getDocument($id, $options);
        } catch (NotFoundException) {
            return false;
        }

        return true;
    }
}
