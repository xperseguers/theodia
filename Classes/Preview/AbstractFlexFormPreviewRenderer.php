<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 3
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Causal\Theodia\Preview;

use Causal\Theodia\Service\TheodiaOrg;
use TYPO3\CMS\Backend\Preview\StandardContentPreviewRenderer;
use TYPO3\CMS\Backend\View\BackendLayout\Grid\GridColumnItem;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\GeneralUtility;

abstract class AbstractFlexFormPreviewRenderer extends StandardContentPreviewRenderer
{
    // Self-referential 'abstract' declaration
    public const PLUGIN_NAME = self::PLUGIN_NAME;

    protected int $typo3Version;

    /** @var array<string, mixed>|\ArrayAccess<string, mixed> */
    protected $flexFormData;

    /** @var string */
    protected $labelPrefix;

    public function renderPageModulePreviewContent(GridColumnItem $item): string
    {
        $out = [];
        $languageService = $this->getLanguageService();
        $this->labelPrefix = 'LLL:EXT:theodia/Resources/Private/Language/locallang_db.xlf:plugins.' . strtolower(static::PLUGIN_NAME) . '.';

        $pluginTitle = $languageService->sL($this->labelPrefix . 'title');
        $out[] = '<strong>' . htmlspecialchars($pluginTitle) . '</strong>';

        $apiProblem = TheodiaOrg::getApiProblem();
        if ($apiProblem !== null) {
            $message = $languageService->sL('LLL:EXT:theodia/Resources/Private/Language/locallang_db.xlf:apiProblem.' . $apiProblem['problem']);
            $details = array_filter([
                $apiProblem['detail'],
                date('Y-m-d H:i', $apiProblem['time']),
            ]);
            $out[] = '<div class="alert alert-danger mt-2 mb-0" role="alert">'
                . htmlspecialchars($message)
                . '<br><small>' . htmlspecialchars(implode(' - ', $details)) . '</small>'
                . '</div>';
        }

        $this->typo3Version = (new Typo3Version())->getMajorVersion();
        if ($this->typo3Version >= 14) {
            $record = $item->getRecord()->toArray();
            $this->flexFormData = $record['pi_flexform'];
        } else {
            $record = $item->getRecord();
            $this->flexFormData = GeneralUtility::xml2array($record['pi_flexform']);
        }

        if (is_array($this->flexFormData) || $this->flexFormData instanceof \ArrayAccess) {
            if ($this->typo3Version >= 14) {
                $cssClasses = 'table table-sm table-vertical-top mt-3 mb-0';
            } else {
                $cssClasses = 'table table-sm mt-3 mb-0';
            }
            $out[] = '<table class="' . $cssClasses . '">';
            $this->renderFlexFormPreviewContent($record, $out);
            $out[] = '</table>';
        }

        return implode("\n", $out);
    }

    /**
     * @param array<string, mixed> $record
     * @param list<string> $out
     */
    abstract protected function renderFlexFormPreviewContent(array $record, array &$out): void;

    protected function showError(string $text): string
    {
        $errorPattern = '<span class="badge badge-danger">%s</span>';
        return sprintf($errorPattern, $text);
    }

    protected function getFieldFromFlexForm(string $key, string $sheet = 'sDEF'): ?string
    {
        if ($this->typo3Version >= 14) {
            /** @var object{getSheets: callable} $flexFormData */
            $flexFormData = $this->flexFormData;
            $sheets = $flexFormData->getSheets();
            $keyParts = explode('.', $key);
            $value = null;
            if (isset($sheets[$sheet])) {
                $current = $sheets[$sheet];
                foreach ($keyParts as $part) {
                    if (isset($current[$part])) {
                        $current = $current[$part];
                    } else {
                        return null;
                    }
                }
                return is_array($current) ? implode(',', $current) : (string)$current;
            }
        } else {
            $flexForm = $this->flexFormData;
            if (isset($flexForm['data'])) {
                $flexForm = $flexForm['data'];
                return $flexForm[$sheet]['lDEF'][$key]['vDEF'] ?? null;
            }
        }

        return null;
    }

    protected function addTableRow(string $label, string $content): string
    {
        $cssClasses = $this->typo3Version >= 14 ? '' : 'align-top';

        $out[] = '<tr>';
        $out[] = '<td class="' . $cssClasses . '">' . htmlspecialchars($label) . '</td>';
        $out[] = '<td class="' . $cssClasses . '" style="font-weight: bold">' . $content . '</td>';
        $out[] = '</tr>';

        return implode("\n", $out);
    }

    protected function describeBoolean(bool $value = true): string
    {
        $key = 'LLL:EXT:beuser/Resources/Private/Language/locallang.xlf:';
        $key .= $value ? 'yes' : 'no';

        return htmlspecialchars($this->getLanguageService()->sL($key));
    }
}
