<?php
declare(strict_types=1);
namespace OCA\Library\Http;

final class CatalogueFilterRequest {
    public static function fromRequest(\OCP\IRequest $request, array $invalidReviewKeys = []): array {
        $scope = (string)$request->getParam('searchScope', '');
        $statistic = $request->getParam('statistic', '');
        return [
            'share' => trim((string)$request->getParam('share', '')),
            'sharedFolder' => trim((string)$request->getParam('sharedFolder', '')),
            'q' => trim((string)$request->getParam('q', '')),
            'statistic' => $statistic === '' ? '' : \OCA\Library\Service\LibraryStatisticsFilter::requestValue($statistic),
            'searchScope' => in_array($scope, \OCA\Library\Service\CatalogueSearch::SCOPES, true)
                && trim((string)$request->getParam('q', '')) !== '' ? $scope : '',
            'view' => trim((string)$request->getParam('view', 'compact')),
            'periodicalOnly' => $request->getParam('periodicalOnly') === '1' ? '1' : '',
            'type' => trim((string)$request->getParam('type', '')),
            'publisher' => trim((string)$request->getParam('publisher', '')),
            'publication' => trim((string)$request->getParam('publication', '')),
            'year' => trim((string)$request->getParam('year', '')),
            'language' => trim((string)$request->getParam('language', '')),
            'creator' => trim((string)$request->getParam('creator', '')),
            'authorId' => trim((string)$request->getParam('authorId', '')),
            'seriesId' => trim((string)$request->getParam('seriesId', '')),
            'genreId' => trim((string)$request->getParam('genreId', '')),
            'format' => trim((string)$request->getParam('format', '')),
            'tag' => trim((string)$request->getParam('tag', '')),
            'shelf' => trim((string)$request->getParam('shelf', '')),
            'folder' => trim((string)$request->getParam('folder', '')),
            'status' => ReviewQueryPolicy::normalizeStatus($request->getParam('status', ''), $invalidReviewKeys),
            'workflowStatus' => trim((string)$request->getParam('workflowStatus', '')),
            'subject' => \OCA\Library\Service\SubjectTopics::label($request->getParam('subject', ''), multiline: true),
            'subjectFilters' => self::subjectFiltersFromRequest($request),
            'rules' => \OCA\Library\Service\CatalogueRules::normalize($request->getParam('rules', '')),
            'presence' => \OCA\Library\Service\ValuePresence::normalize($request->getParam('presence', '')),
            'classificationBranch' => trim((string)$request->getParam('classificationBranch', '')),
            'classification' => trim((string)$request->getParam('classification', '')),
            'manuallyEdited' => $request->getParam('manuallyEdited') === '1' ? '1' : '',
            'scannerConflicts' => ReviewQueryPolicy::normalizeReviewValue('scannerConflicts', $request->getParam('scannerConflicts', ''), $invalidReviewKeys),
            'starred' => trim((string)$request->getParam('starred', '')),
            'recentlyOpened' => trim((string)$request->getParam('recentlyOpened', '')),
            'markedForDeletion' => ReviewQueryPolicy::normalizeReviewValue('markedForDeletion', $request->getParam('markedForDeletion', ''), $invalidReviewKeys),
            'needsMetadata' => ReviewQueryPolicy::normalizeReviewValue('needsMetadata', $request->getParam('needsMetadata', ''), $invalidReviewKeys),
            'coverReview' => ReviewQueryPolicy::normalizeReviewValue('coverReview', $request->getParam('coverReview', ''), $invalidReviewKeys),
            'noCreator' => ReviewQueryPolicy::normalizeReviewValue('noCreator', $request->getParam('noCreator', ''), $invalidReviewKeys),
            'noPublication' => ReviewQueryPolicy::normalizeReviewValue('noPublication', $request->getParam('noPublication', ''), $invalidReviewKeys),
            'noDate' => ReviewQueryPolicy::normalizeReviewValue('noDate', $request->getParam('noDate', ''), $invalidReviewKeys),
            'titleFromFilename' => ReviewQueryPolicy::normalizeReviewValue('titleFromFilename', $request->getParam('titleFromFilename', ''), $invalidReviewKeys),
            'noDescription' => ReviewQueryPolicy::normalizeReviewValue('noDescription', $request->getParam('noDescription', ''), $invalidReviewKeys),
            'unsupportedContainer' => ReviewQueryPolicy::normalizeReviewValue('unsupportedContainer', $request->getParam('unsupportedContainer', ''), $invalidReviewKeys),
            'weakMetadata' => ReviewQueryPolicy::normalizeReviewValue('weakMetadata', $request->getParam('weakMetadata', ''), $invalidReviewKeys),
            'unreviewedImports' => ReviewQueryPolicy::normalizeReviewValue('unreviewedImports', $request->getParam('unreviewedImports', ''), $invalidReviewKeys),
            'sort' => trim((string)$request->getParam('sort', '')),
        ];
    }

    private static function subjectFiltersFromRequest(\OCP\IRequest $request): string {
        $labels = \OCA\Library\Service\SubjectTopics::filters(['subjectFilters' => $request->getParam('subjectFilters', '')]);
        return $labels === [] ? '' : json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function returnParameters(array $filters): array {
        return array_filter($filters, static fn ($value) => is_string($value) && $value !== '');
    }
}
