<?php

declare(strict_types=1);

namespace Valantic\ElasticaBridgeBundle\Tests\Unit\Service;

use Elastica\Document;
use Elastica\Exception\NotFoundException;
use Elastica\Index;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Valantic\ElasticaBridgeBundle\Document\DocumentInterface;
use Valantic\ElasticaBridgeBundle\Enum\DocumentType;
use Valantic\ElasticaBridgeBundle\Index\IndexInterface;
use Valantic\ElasticaBridgeBundle\Repository\IndexRepository;
use Valantic\ElasticaBridgeBundle\Service\DocumentHelper;
use Valantic\ElasticaBridgeBundle\Service\PropagateChanges;
use Valantic\ElasticaBridgeBundle\Tests\Helpers\PimcoreElementFactory;

/**
 * Documents that do not implement ParamsAwareInterface must behave exactly as before params existed.
 * Unlike PropagateChangesTest, this uses the real DocumentHelper, so the params are not mocked.
 */
class PropagateChangesWithoutParamsTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private PropagateChanges $service;

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new \ReflectionClass(PropagateChanges::class);
        $property = $reflection->getProperty('isPropagationStopped');
        $property->setAccessible(true);
        $property->setValue(null, false);

        $eventDispatcher = \Mockery::mock(EventDispatcherInterface::class);
        $eventDispatcher->shouldReceive('dispatch')->andReturnUsing(static fn ($event) => $event);

        $this->service = new PropagateChanges(
            \Mockery::mock(IndexRepository::class),
            new DocumentHelper(),
            \Mockery::mock(MessageBusInterface::class),
            $eventDispatcher,
        );
    }

    public static function operationProvider(): array
    {
        return [
            'insert' => [false, true, 1, 0],
            'update' => [true, true, 1, 0],
            'delete' => [true, false, 0, 1],
            'nothing' => [false, false, 0, 0],
        ];
    }

    /**
     * The params Elastica sets on every document by itself, i.e. none of ours (e.g. `routing`).
     *
     * @return array<string,mixed>
     */
    private static function elasticaDefaultParams(): array
    {
        return (new Document('object1', []))->getParams();
    }

    #[DataProvider('operationProvider')]
    public function testHandleIndexUsesNoParamsAndNoStaleCopyCleanup(
        bool $isPresent,
        bool $shouldIndex,
        int $expectedAddCalls,
        int $expectedDeleteCalls,
    ): void {
        $element = PimcoreElementFactory::createDataObject(1);

        $document = $this->createDocumentFor($element, $shouldIndex);
        $index = \Mockery::mock(IndexInterface::class);
        $index->shouldReceive('findDocumentInstanceByPimcore')->with($element)->andReturn($document);
        $index->shouldReceive('subscribedDocuments')->andReturn([$document::class]);

        $elasticaIndex = \Mockery::mock(Index::class);
        $lookup = $elasticaIndex->shouldReceive('getDocument')->once()->with('object1', \Mockery::mustBe([]));

        if ($isPresent) {
            $lookup->andReturn(new Document('object1', []));
        } else {
            $lookup->andThrow(new NotFoundException('not found'));
        }

        $elasticaIndex
            ->shouldReceive('addDocument')
            ->times($expectedAddCalls)
            ->with(\Mockery::on(static fn (Document $document): bool => $document->getId() === 'object1' && $document->getParams() === self::elasticaDefaultParams()))
        ;
        $elasticaIndex->shouldReceive('deleteById')->times($expectedDeleteCalls)->with('object1', \Mockery::mustBe([]));
        $elasticaIndex->shouldReceive('deleteByQuery')->never();

        $this->service->handleIndex($element, $index, $elasticaIndex);
    }

    private function createDocumentFor(object $element, bool $shouldIndex): MockInterface
    {
        $document = \Mockery::mock(DocumentInterface::class);
        $document->shouldReceive('getElasticsearchId')->with($element)->andReturn('object1');
        $document->shouldReceive('shouldIndex')->with($element)->andReturn($shouldIndex);
        $document->shouldReceive('getType')->andReturn(DocumentType::DATA_OBJECT);
        $document->shouldReceive('getSubType')->andReturn('TestClass');
        $document->shouldReceive('getNormalized')->with($element)->andReturn([]);

        return $document;
    }
}
