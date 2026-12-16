<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\Mapping\Operator\Simple;

use Pimcore\Bundle\DataImporterBundle\Exception\InvalidConfigurationException;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\LanguageVisibilityInterface;
use Pimcore\Bundle\DataImporterBundle\Mapping\Apply\MappingApplicationScopeAwareTrait;
use Pimcore\Bundle\DataImporterBundle\Mapping\Operator\AbstractOperator;
use Pimcore\Bundle\DataImporterBundle\Mapping\Type\TransformationDataTypeService;
use Pimcore\Bundle\DataImporterBundle\PimcoreDataImporterBundle;
use Pimcore\Model\Element\ElementInterface;

/**
 * @internal
 */
final class ObjectField extends AbstractOperator
{
    use MappingApplicationScopeAwareTrait;

    private string $attribute;

    private string $forwardParameter;

    public function setSettings(array $settings): void
    {
        // are there better defautls than empty string?
        $this->attribute = $settings['attribute'] ?? '';
        $this->forwardParameter = $settings['forwardParameter'] ?? '';
    }

    private function logWarning(string $logMessage): void
    {
        if ($this->reportWarningIfAppliedWithoutSaving($logMessage)) {
            return;
        }

        $this->applicationLogger->warning($logMessage . ' ', [
            'component' => PimcoreDataImporterBundle::LOGGER_COMPONENT_PREFIX . $this->configName,
        ]);
    }

    public function process(mixed $inputData, bool $dryRun = false): mixed
    {
        if (!$inputData instanceof ElementInterface) {
            $this->logWarning('Receveid a non ElementInterface to process.');

            return null;
        }

        if (!$this->attribute) {
            $this->logWarning('No attribute provided.');

            return null;
        }

        // better to pull full logic from ObjectFieldGetter / AnyGetter
        $getter = 'get' . ucfirst($this->attribute);

        if (!method_exists($inputData, $getter)) {
            $this->logWarning('Method ' .  $getter . ' not found on provided object.');

            return null;
        }

        // a localized field is read in the language given, else in Pimcore's current one
        $language = $this->forwardParameter !== '' ? $this->forwardParameter : null;
        if (!$this->readableField($inputData, $this->attribute, $language)) {
            // an empty value would clear the target, and only a warning makes the caller refuse the row
            $this->logWarning(LanguageVisibilityInterface::REFUSED);

            return null;
        }

        if ($this->forwardParameter) {
            $value = $inputData->$getter($this->forwardParameter);
        } else {
            $value = $inputData->$getter();
        }

        // this expands paths
        if ($value instanceof ElementInterface) {
            $visible = $this->visibleReference($value);
            if ($visible === null) {
                // an empty value would clear the target, and only a warning makes the caller refuse the row
                $this->logWarning('The related element cannot be read.');

                return null;
            }

            $value = $visible->getFullPath();
        }

        return $value;
    }

    /**
     *
     * @throws InvalidConfigurationException
     */
    public function evaluateReturnType(string $inputType, ?int $index = null): string
    {
        if ($inputType === TransformationDataTypeService::DATA_OBJECT) {
            // for numerics?
            return TransformationDataTypeService::DEFAULT_TYPE;
        } else {
            throw new InvalidConfigurationException(
                sprintf(
                    "Unsupported input type '%s' for load data object operator at transformation position %s",
                    $inputType,
                    $index
                )
            );
        }
    }
}
