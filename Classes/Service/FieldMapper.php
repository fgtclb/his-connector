<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Service;

use FGTCLB\HisClientFacade\Exception\IncompleteResponseException;
use FGTCLB\HisClientFacade\Model\PartialEntityInterface;
use FGTCLB\HisConnector\Configuration\FieldMapping;
use FGTCLB\HisConnector\Configuration\SourceExpression;
use FGTCLB\HisConnector\Configuration\ValueMapping;
use FGTCLB\HisConnector\Exception\FieldMappingException;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Symfony\Component\PropertyAccess\Exception\ExceptionInterface as PropertyAccessExceptionInterface;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use TYPO3\CMS\Core\ExpressionLanguage\Resolver;

/**
 * Applies mapping configuration (source field or expression, value mapping, default values)
 * on a field level. For field mappings that don't use Symfony expressions, access to non-existent
 * variables is treated as an error, while access to non-existent properties results in a "null"
 * value, unless fallbackValue is specified.
 * Within Symfony expressions, the (rather strict) expression rules apply, which means that access
 * to subproperties of nullable values need the ? operator.
 */
#[Autoconfigure(public: true)]
final readonly class FieldMapper
{
    private Resolver $expressionLanguage;
    private PropertyAccessorInterface $propertyAccessor;

    public function __construct()
    {
        $this->expressionLanguage = new Resolver('his_connector', []);
        $this->propertyAccessor = PropertyAccess::createPropertyAccessorBuilder()
            ->disableExceptionOnInvalidPropertyPath()
            ->disableExceptionOnInvalidIndex()
            ->getPropertyAccessor();
    }

    /**
     * @param array<string, mixed> $availableVariables
     * @throws IncompleteResponseException If the mapping uses data HIS failed to send
     */
    public function applyFieldMapping(FieldMapping $fieldMapping, array $availableVariables): mixed
    {
        if ($fieldMapping->sourceField instanceof SourceExpression) {
            $this->assertExpressionUsesAvailableProperties($fieldMapping, $fieldMapping->sourceField, $availableVariables);
            try {
                $sourceValue = $this->expressionLanguage->evaluate($fieldMapping->sourceField->sourceExpression, $availableVariables);
            } catch (SyntaxError $e) {
                throw new FieldMappingException(sprintf(
                    'Unable to map "%s.%s" due to invalid expression syntax "%s": %s',
                    $fieldMapping->tableName,
                    $fieldMapping->fieldName,
                    $fieldMapping->sourceField->sourceExpression,
                    $e->getMessage(),
                ), 1788341861, $e);
            } catch (IncompleteResponseException $e) {
                throw $e;
            } catch (\Exception $e) {
                throw new FieldMappingException(sprintf(
                    'Unable to map "%s.%s" with expression "%s": %s',
                    $fieldMapping->tableName,
                    $fieldMapping->fieldName,
                    $fieldMapping->sourceField->sourceExpression,
                    $e->getMessage(),
                ), 1788341862, $e);
            }
        } elseif (!array_key_exists($fieldMapping->sourceField->variableName, $availableVariables)) {
            throw new FieldMappingException(sprintf(
                'Unable to map "%s.%s" with field "%s": variable "%s" does not exist',
                $fieldMapping->tableName,
                $fieldMapping->fieldName,
                $fieldMapping->sourceField->sourceField,
                $fieldMapping->sourceField->variableName,
            ), 1788341863);
        } else {
            $sourceValue = $availableVariables[$fieldMapping->sourceField->variableName];
            foreach ($fieldMapping->sourceField->accessorPath as $property) {
                if (!is_object($sourceValue) && !is_array($sourceValue)) {
                    $sourceValue = null;
                    break;
                }
                if ($sourceValue instanceof PartialEntityInterface && in_array($property, $sourceValue->getUnavailableProperties(), true)) {
                    throw new IncompleteResponseException(sprintf(
                        'Unable to map "%s.%s" with field "%s": property "%s" is unavailable',
                        $fieldMapping->tableName,
                        $fieldMapping->fieldName,
                        $fieldMapping->sourceField->sourceField,
                        $property,
                    ), 1797429304);
                }
                try {
                    $sourceValue = $this->propertyAccessor->getValue($sourceValue, $property);
                } catch (PropertyAccessExceptionInterface $e) {
                    $sourceValue = null;
                    break;
                }
            }
        }
        return $this->applyValueMapping($sourceValue, $fieldMapping);
    }

    /**
     * Expressions cannot be inspected while they are evaluated, so this only
     * detects direct access to an unavailable property of a variable, such as
     * "orgUnit.parent" or "person?.academicdegree".
     *
     * @param array<string, mixed> $availableVariables
     */
    private function assertExpressionUsesAvailableProperties(FieldMapping $fieldMapping, SourceExpression $sourceExpression, array $availableVariables): void
    {
        foreach ($availableVariables as $variableName => $variable) {
            if (!$variable instanceof PartialEntityInterface) {
                continue;
            }
            foreach ($variable->getUnavailableProperties() as $property) {
                $pattern = '/(?<![\\w.$])' . preg_quote($variableName, '/') . '\\s*\\??\\.\\s*' . preg_quote($property, '/') . '\\b/';
                if (preg_match($pattern, $sourceExpression->sourceExpression) === 1) {
                    throw new IncompleteResponseException(sprintf(
                        'Unable to map "%s.%s" with expression "%s": property "%s.%s" is unavailable',
                        $fieldMapping->tableName,
                        $fieldMapping->fieldName,
                        $sourceExpression->sourceExpression,
                        $variableName,
                        $property,
                    ), 1797429305);
                }
            }
        }
    }

    private function applyValueMapping(mixed $sourceValue, FieldMapping $fieldMapping): mixed
    {
        $valueMapping = array_find(
            $fieldMapping->valueMapping ?? [],
            fn(ValueMapping $item) => $item->source === $sourceValue,
        );
        return $valueMapping->target ?? $fieldMapping->valueMappingDefault ?? $sourceValue ?? $fieldMapping->fallbackValue;
    }
}
