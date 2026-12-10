<?php

declare(strict_types=1);

namespace Valantic\ElasticaBridgeBundle\Document;

use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Tool;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Collection of helpers for normalizing a DataObject.
 *
 * @template TElement of Concrete
 */
trait DataObjectNormalizerTrait
{
    protected LocaleServiceInterface $localeService;

    #[Required]
    public function setLocaleService(LocaleServiceInterface $localeService): void
    {
        $this->localeService = $localeService;
    }

    /**
     * Given $element, collect data from the localized fields $fields (optionally using fallback values)
     * and return a normalized array.
     *
     * $fields can be a simple array of strings, an array of 'elasticField' => 'pimcoreField', or even
     * 'elasticField' => fn ($element, $locale) -- or a mix of these options.
     *
     * @see \App\Elasticsearch\Index\Product\Document\ProductIndexDocument::getNormalized for a usage example
     *
     * @param TElement $element
     * @param string[]|callable[] $fields
     *
     * @return array{localized: array<string, array<string, mixed>>}
     *
     * @throws \Exception
     */
    protected function localizedAttributes(
        Concrete $element,
        array $fields,
        bool $useFallbackValues = true,
    ): array {
        if ($useFallbackValues) {
            $origLocale = $this->localeService->getLocale();
            $getFallbackValuesOrig = Localizedfield::getGetFallbackValues();
            Localizedfield::setGetFallbackValues(true);
        }

        $result = [];

        foreach ($this->getLocales() as $locale) {
            if ($useFallbackValues) {
                $this->localeService->setLocale($locale);
            }

            $result[$locale] = [];

            foreach ($this->expandFields($fields) as $target => $source) {
                $result[$locale][$target] = is_callable($source)
                    ? $source($element, $locale)
                    : $element->get($source, $locale);
            }
        }

        if ($useFallbackValues) {
            $this->localeService->setLocale($origLocale);
            Localizedfield::setGetFallbackValues($getFallbackValuesOrig);
        }

        return [DocumentInterface::ATTRIBUTE_LOCALIZED => $result];
    }

    /**
     * Given $element, collect data from the plain (e.g. input, number etc.) fields $fields and return a normalized array.
     *
     * $fields can be a simple array of strings, an array of 'elasticField' => 'pimcoreField', or even
     * 'elasticField' => function($element) -- or a mix of these options.
     *
     * @see \App\Elasticsearch\Index\Product\Document\ProductIndexDocument::getNormalized for a usage example
     *
     * @param TElement $element
     * @param string[]|callable[] $fields
     *
     * @return array<string, mixed>
     *
     * @throws \Exception
     */
    protected function plainAttributes(Concrete $element, array $fields): array
    {
        $result = [];

        foreach ($this->expandFields($fields) as $target => $source) {
            $result[$target] = is_callable($source) ? $source($element) : $element->get($source);
        }

        return $result;
    }

    /**
     * Given $element, collect data from the relation fields $fields and return a normalized array.
     *
     * $fields can be a simple array of strings, an array of 'elasticField' => 'pimcoreField', or even
     * 'elasticField' => function($element) -- or a mix of these options.
     *
     * @see \App\Elasticsearch\Index\Product\Document\ProductIndexDocument::getNormalized for a usage example
     *
     * @param TElement $element
     * @param string[]|callable[] $fields
     *
     * @return array<string, mixed>
     *
     * @throws \Exception
     */
    protected function relationAttributes(Concrete $element, array $fields): array
    {
        $result = [];

        foreach ($this->expandFields($fields) as $target => $source) {
            $ids = [];
            $data = is_callable($source) ? $source($element) : $element->get($source);

            if ($data === null) {
                $result[$target] = null;

                continue;
            }

            if (!is_iterable($data)) {
                $result[$target] = $data->getId();

                continue;
            }

            /** @var Concrete $relation */
            foreach ($data as $relation) {
                $ids[] = $relation->getId();
            }

            $result[$target] = $ids;
        }

        return $result;
    }

    /**
     * Returns a normalized array of IDs of the direct children of $element, optionally limited by $objectTypes.
     *
     * @param string[] $objectTypes
     *
     * @see \App\Elasticsearch\Index\Product\Document\ProductIndexDocument::getNormalized for a usage example
     *
     * @return array{children: array<int, int>}
     */
    protected function children(
        Concrete $element,
        array $objectTypes = [AbstractObject::OBJECT_TYPE_OBJECT, AbstractObject::OBJECT_TYPE_FOLDER],
    ): array {
        $ids = [];

        /** @var Concrete $child */
        foreach ($element->getChildren($objectTypes) as $child) {
            $ids[] = $child->getId();
        }

        return [
            DocumentInterface::ATTRIBUTE_CHILDREN => array_values(array_filter($ids)),
        ];
    }

    /**
     * Returns a normalized array of IDs of all (recursive) children of $element, optionally limited by $objectTypes.
     *
     * @param string[] $objectTypes
     * @param int[] $carry
     *
     * @see \App\Elasticsearch\Index\Product\Document\ProductIndexDocument::getNormalized for a usage example
     *
     * @return array{childrenRecursive: array<int, int>}
     */
    protected function childrenRecursive(
        Concrete $element,
        array $objectTypes = [AbstractObject::OBJECT_TYPE_OBJECT, AbstractObject::OBJECT_TYPE_FOLDER],
        array $carry = [],
    ): array {
        /** @var Concrete $child */
        foreach ($element->getChildren($objectTypes) as $child) {
            $carry[] = $child->getId();
            $carry = array_values(array_filter($carry));
            $carry = $this->childrenRecursive($child, $objectTypes, $carry)[DocumentInterface::ATTRIBUTE_CHILDREN_RECURSIVE];
        }

        return [DocumentInterface::ATTRIBUTE_CHILDREN_RECURSIVE => array_values(array_filter($carry))];
    }

    /**
     * The locales to use for e.g. $this->localizedAttributes().
     * Can be overridden for customizing that list.
     *
     * @return string[]
     */
    protected function getLocales(): array
    {
        return Tool::getValidLanguages();
    }

    /**
     * @internal
     *
     * @param array<int|string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function expandFields(array $fields): array
    {
        $expanded = [];

        /** @var string $source */
        foreach ($fields as $target => $source) {
            if (is_int($target)) {
                $expanded[$source] = $source;
            } else {
                $expanded[$target] = $source;
            }
        }

        return $expanded;
    }
}
