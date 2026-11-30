<?php

namespace App\Services;

use App\Models\IncidentReport;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Explainable report-to-report retrieval for admin review.
 * Scores are internal ordering hints, never truth or witness probabilities.
 */
final class RelatedLoraReportMatcher
{
    private const GENERIC_TERMS = [
        'a', 'an', 'and', 'ang', 'are', 'at', 'ay', 'be', 'been', 'being', 'by', 'did', 'do', 'does',
        'for', 'from', 'in', 'is', 'it', 'kay', 'mga', 'na', 'naa', 'near', 'nga', 'ni', 'of', 'og', 'on', 'or',
        'pa', 'ra', 'sa', 'si', 'siya', 'the', 'to', 'ug', 'unya', 'was', 'were', 'with',
        'accident', 'accidents', 'emergency', 'help', 'incident', 'report', 'rescue', 'tabang', 'tabangi', 'urgent',
    ];

    private const NEGATION_TERMS = ['di', 'dili', 'never', 'no', 'not', 'wa', 'wala', 'walay', 'without'];

    /** @return array<string, mixed> */
    public function suggestions(IncidentReport $selected): array
    {
        $windowHours = max(1, min(168, (int) config('lora_related_reports.window_hours', 24)));
        $perSideLimit = max(1, min(150, (int) config('lora_related_reports.candidate_limit_per_side', 50)));
        $resultLimit = max(1, min(10, (int) config('lora_related_reports.result_limit', 5)));
        $selectedReceipt = $this->receiptTime($selected);

        $window = [
            'hours_before_and_after' => $windowHours,
            'start' => $selectedReceipt['time']?->subHours($windowHours)->toIso8601String(),
            'end' => $selectedReceipt['time']?->addHours($windowHours)->toIso8601String(),
            'selected_receipt_at' => $selectedReceipt['time']?->toIso8601String(),
            'selected_receipt_label' => $selectedReceipt['label'],
            'basis' => 'Server receipt/record time is only a retrieval context. Delayed LoRa delivery means it is not incident time.',
        ];

        if (! $selectedReceipt['time']) {
            return [
                'state' => 'insufficient_information',
                'message' => 'A server receipt time is not available, so a bounded search window cannot be formed. Review this report on its own evidence.',
                'search_window' => $window,
                'candidates' => [],
            ];
        }

        $selectedFeatures = $this->reportFeatures($selected);
        if ($selectedFeatures['landmark']['tokens'] === [] && $selectedFeatures['description']['tokens'] === []) {
            return [
                'state' => 'insufficient_information',
                'message' => 'There is not enough landmark or description text to compare. Review this report on its own evidence.',
                'search_window' => $window,
                'candidates' => [],
            ];
        }

        $receiptAt = $selectedReceipt['time'];
        $from = $receiptAt->subHours($windowHours)->toDateTimeString();
        $to = $receiptAt->addHours($windowHours)->toDateTimeString();
        $before = $this->candidateQuery($selected)
            ->whereRaw('COALESCE(transmitted_at, created_at) >= ?', [$from])
            ->whereRaw('COALESCE(transmitted_at, created_at) < ?', [$receiptAt->toDateTimeString()])
            ->orderByRaw('COALESCE(transmitted_at, created_at) DESC')
            ->limit($perSideLimit)
            ->get();
        $after = $this->candidateQuery($selected)
            ->whereRaw('COALESCE(transmitted_at, created_at) >= ?', [$receiptAt->toDateTimeString()])
            ->whereRaw('COALESCE(transmitted_at, created_at) <= ?', [$to])
            ->orderByRaw('COALESCE(transmitted_at, created_at) ASC')
            ->limit($perSideLimit)
            ->get();

        $candidates = $before->concat($after)
            ->unique(fn (IncidentReport $candidate): string => $this->identityKey($candidate))
            ->values();

        $matches = [];
        foreach ($candidates as $candidate) {
            $analysis = $this->compare($selected, $candidate);
            if (! $analysis['is_suggestion']) {
                continue;
            }

            $matches[] = $analysis;
        }

        usort($matches, static fn (array $left, array $right): int => $right['_rank'] <=> $left['_rank']);
        $matches = array_slice($matches, 0, $resultLimit);
        foreach ($matches as &$match) {
            unset($match['_rank'], $match['is_suggestion']);
        }
        unset($match);

        return [
            'state' => $matches === [] ? 'empty' : 'matches',
            'message' => $matches === []
                ? 'No related reports found in the selected search window. Review this report on its own evidence.'
                : 'These separate submissions may describe the same incident. Similarity does not confirm the event or show that witnesses are independent.',
            'search_window' => $window,
            'candidate_sampled' => $candidates->count(),
            'candidates' => $matches,
        ];
    }

    /** @return array<string, mixed> */
    public function compare(IncidentReport $selected, IncidentReport $candidate): array
    {
        $selectedFeatures = $this->reportFeatures($selected);
        $candidateFeatures = $this->reportFeatures($candidate);

        $landmarkOverlap = array_values(array_intersect(
            $selectedFeatures['landmark']['tokens'],
            $candidateFeatures['landmark']['tokens'],
        ));
        $descriptionOverlap = array_values(array_intersect(
            $selectedFeatures['description']['tokens'],
            $candidateFeatures['description']['tokens'],
        ));

        $landmarkSignal = max(
            $this->jaccard($selectedFeatures['landmark']['tokens'], $candidateFeatures['landmark']['tokens']),
            $this->trigramDice($selectedFeatures['landmark']['signal_text'], $candidateFeatures['landmark']['signal_text']),
        );
        $descriptionJaccard = $this->jaccard($selectedFeatures['description']['tokens'], $candidateFeatures['description']['tokens']);
        $descriptionTrigrams = $this->trigramDice($selectedFeatures['description']['signal_text'], $candidateFeatures['description']['signal_text']);
        $descriptionSignal = max($descriptionJaccard, $descriptionTrigrams * 0.8);

        $landmarkBothUsable = count($selectedFeatures['landmark']['tokens']) >= 2
            && count($candidateFeatures['landmark']['tokens']) >= 2;
        $landmarkMatch = $landmarkBothUsable && (
            count($landmarkOverlap) >= 1 && $landmarkSignal >= 0.22
            || $this->trigramDice($selectedFeatures['landmark']['signal_text'], $candidateFeatures['landmark']['signal_text']) >= 0.48
        );

        $descriptionBothUsable = count($selectedFeatures['description']['tokens']) >= 2
            && count($candidateFeatures['description']['tokens']) >= 2;
        $descriptionMatch = $descriptionBothUsable && (
            count($descriptionOverlap) >= 2 && $descriptionSignal >= 0.16
            || $descriptionTrigrams >= 0.38
        );

        // A shared landmark can help retrieve reports with short descriptions,
        // but at least one meaningful description term must also overlap.
        $shortDescriptionLandmarkMatch = $landmarkMatch && count($descriptionOverlap) >= 1;
        $isSuggestion = $shortDescriptionLandmarkMatch || $descriptionMatch;

        $reasons = [];
        $cautions = [];
        if ($landmarkOverlap !== []) {
            $reasons[] = 'Landmark wording overlaps in: '.implode(', ', array_slice($landmarkOverlap, 0, 6)).'.';
        } elseif ($landmarkMatch) {
            $reasons[] = 'Landmark spelling or character patterns are similar after capitalization, punctuation, and spacing normalization.';
        }
        if ($descriptionOverlap !== []) {
            $reasons[] = 'Description terms overlap in: '.implode(', ', array_slice($descriptionOverlap, 0, 8)).'.';
        } elseif ($descriptionMatch) {
            $reasons[] = 'Description character patterns are similar after basic normalization; inspect both original descriptions.';
        }

        $selectedLandmark = trim((string) $selected->lora_incident_landmark);
        $candidateLandmark = trim((string) $candidate->lora_incident_landmark);
        if ($selectedLandmark === '' || $candidateLandmark === '') {
            $cautions[] = 'A landmark is missing from one or both reports.';
        } elseif (! $landmarkMatch) {
            $cautions[] = 'There is little matching landmark wording. The incident places may differ; registered node locations are not incident GPS.';
        }

        if (trim((string) $selected->description) === '' || trim((string) $candidate->description) === '') {
            $cautions[] = 'A description is missing from one or both reports.';
        }

        $selectedNegations = $selectedFeatures['description']['negations'];
        $candidateNegations = $candidateFeatures['description']['negations'];
        if ($selectedNegations !== $candidateNegations) {
            $reasons[] = 'Negation wording differs: selected report ['.($selectedNegations === [] ? 'none found' : implode(', ', $selectedNegations))
                .']; other report ['.($candidateNegations === [] ? 'none found' : implode(', ', $candidateNegations))
                .']. Read the original text; no contradiction is inferred.';
        }

        if ($selected->lora_sender_id !== $candidate->lora_sender_id) {
            $cautions[] = 'The reports came through different origin nodes; this does not establish independent witnesses.';
        }

        $selectedReceipt = $this->receiptTime($selected);
        $candidateReceipt = $this->receiptTime($candidate);
        if ($selectedReceipt['time'] && $candidateReceipt['time']) {
            $windowSeconds = max(1, min(168, (int) config('lora_related_reports.window_hours', 24))) * 3600;
            if ($selectedReceipt['time']->diffInSeconds($candidateReceipt['time'], true) <= $windowSeconds) {
                $reasons[] = 'Both server receipt/record times are inside the selected search window; delivery timing is not incident timing.';
            } else {
                $cautions[] = 'The server receipt/record times are outside the configured suggestion window. Their timing does not establish when the incident happened.';
            }
        }

        $selectedLocation = trim((string) $selected->location_text);
        $candidateLocation = trim((string) $candidate->location_text);
        if ($selectedLocation !== '' && $candidateLocation !== '' && $selectedLocation !== $candidateLocation) {
            $cautions[] = 'Registered origin-node location descriptions differ. These locations identify the nodes, not the exact incident sites.';
        }

        if ($reasons === []) {
            $cautions[] = 'There is not enough comparable text for a reliable wording explanation.';
        }

        return [
            'is_suggestion' => $isSuggestion,
            'kind' => $descriptionMatch && ! $landmarkMatch ? 'description_overlap_check_landmarks' : 'combined_wording_review',
            'reasons' => array_values(array_unique($reasons)),
            'cautions' => array_values(array_unique($cautions)),
            'selected' => $this->reportCard($selected),
            'candidate' => $this->reportCard($candidate),
            '_rank' => ($landmarkSignal * 0.55) + ($descriptionSignal * 0.45),
        ];
    }

    private function candidateQuery(IncidentReport $selected): Builder
    {
        $query = IncidentReport::query()
            ->where('transmission_type', 'lora')
            ->where('id', '!=', $selected->getKey());

        if (filled($selected->lora_sender_id) && filled($selected->lora_sequence)) {
            $query->where(function (Builder $identity) use ($selected): void {
                $identity->whereNull('lora_sender_id')
                    ->orWhere('lora_sender_id', '!=', $selected->lora_sender_id)
                    ->orWhereNull('lora_sequence')
                    ->orWhere('lora_sequence', '!=', $selected->lora_sequence);
            });
        }

        return $query;
    }

    /** @return array{time: CarbonImmutable|null, label: string} */
    private function receiptTime(IncidentReport $report): array
    {
        $value = $report->transmitted_at ?? $report->created_at;
        if (! $value) {
            return ['time' => null, 'label' => 'Server receipt time not recorded'];
        }

        $time = $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)->utc()
            : CarbonImmutable::parse((string) $value)->utc();

        return [
            'time' => $time,
            'label' => $report->transmitted_at !== null
                ? 'Server receipt recorded in transmitted_at'
                : 'Server record creation time; separate receipt time not recorded',
        ];
    }

    /** @return array<string, mixed> */
    private function reportCard(IncidentReport $report): array
    {
        $receipt = $this->receiptTime($report);
        $verification = $report->lora_verification ?: 'unverified';
        $missing = [];
        if (blank($report->reporter_name)) $missing[] = 'Reporter name not supplied (names are self-declared).';
        if (blank($report->lora_sender_id)) $missing[] = 'Origin node not recorded.';
        if (blank($report->lora_incident_landmark)) $missing[] = 'Incident landmark not supplied.';
        if (blank($report->description)) $missing[] = 'Description not supplied.';
        if ($receipt['time'] === null) $missing[] = 'Server receipt/record time not recorded.';
        if ($report->latitude === null || $report->longitude === null) $missing[] = 'Registered origin-node coordinates not configured.';

        return [
            'id' => $report->getKey(),
            'report_code' => (string) $report->report_code,
            'message_id' => $report->lora_sequence,
            'origin_node' => $report->lora_sender_id ?: 'Unknown origin node',
            'reporter_name' => filled($report->reporter_name) ? (string) $report->reporter_name : null,
            'location_text' => filled($report->location_text) ? (string) $report->location_text : null,
            'registered_coordinates' => $report->latitude !== null && $report->longitude !== null
                ? (string) $report->latitude.', '.(string) $report->longitude
                : null,
            'landmark' => filled($report->lora_incident_landmark) ? (string) $report->lora_incident_landmark : null,
            'description' => (string) $report->description,
            'status' => (string) $report->status,
            'verification' => $verification,
            'receipt_at' => $receipt['time']?->toIso8601String(),
            'receipt_label' => $receipt['label'],
            'missing_information' => $missing,
        ];
    }

    /** @return array{landmark: array<string, mixed>, description: array<string, mixed>} */
    private function reportFeatures(IncidentReport $report): array
    {
        return [
            'landmark' => $this->features((string) $report->lora_incident_landmark),
            'description' => $this->features((string) $report->description),
        ];
    }

    /** @return array{normalized: string, signal_text: string, tokens: list<string>, negations: list<string>} */
    private function features(string $text): array
    {
        $normalized = $this->normalize($text);
        preg_match_all('/[\p{L}\p{N}]+/u', $normalized, $matches);
        $allTokens = array_values(array_unique(array_filter(
            $matches[0] ?? [],
            static fn (string $token): bool => mb_strlen($token, 'UTF-8') > 1 || preg_match('/^\p{N}+$/u', $token) === 1,
        )));
        $tokens = array_values(array_diff($allTokens, self::GENERIC_TERMS));

        return [
            'normalized' => $normalized,
            'signal_text' => implode(' ', $tokens),
            'tokens' => $tokens,
            'negations' => array_values(array_intersect($allTokens, self::NEGATION_TERMS)),
        ];
    }

    private function normalize(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $text = $normalized;
            }
        }

        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** @param list<string> $left @param list<string> $right */
    private function jaccard(array $left, array $right): float
    {
        if ($left === [] || $right === []) {
            return 0.0;
        }

        return count(array_intersect($left, $right)) / count(array_unique([...$left, ...$right]));
    }

    private function trigramDice(string $left, string $right): float
    {
        $leftGrams = $this->trigrams($left);
        $rightGrams = $this->trigrams($right);
        if ($leftGrams === [] || $rightGrams === []) {
            return 0.0;
        }

        return (2 * count(array_intersect($leftGrams, $rightGrams))) / (count($leftGrams) + count($rightGrams));
    }

    /** @return list<string> */
    private function trigrams(string $text): array
    {
        $characters = preg_split('//u', ' '.$text.' ', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($characters) < 3) {
            return [];
        }

        $grams = [];
        for ($index = 0; $index <= count($characters) - 3; $index++) {
            $grams[] = implode('', array_slice($characters, $index, 3));
        }

        return array_values(array_unique($grams));
    }

    private function identityKey(IncidentReport $report): string
    {
        if (filled($report->lora_sender_id) && filled($report->lora_sequence)) {
            return mb_strtolower(trim($report->lora_sender_id).'|'.trim($report->lora_sequence), 'UTF-8');
        }

        return 'row:'.$report->getKey();
    }
}
