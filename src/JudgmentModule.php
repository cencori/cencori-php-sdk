<?php

namespace Cencori;

/**
 * Judgment: structured decisions from decision models. Send a state and typed
 * questions, get back probabilities, never generated text.
 *
 * Question types: 'noul' (yes or no, answered as the probability of yes),
 * 'choice' (one of several options, with a probability each), 'score' (a point
 * on a scale you describe).
 *
 * @example
 * $result = $cencori->judgment->judge('I was charged twice. Please refund the duplicate.', [
 *     'requests_refund' => ['type' => 'noul', 'instructions' => 'Does the customer request a refund?'],
 *     'department' => [
 *         'type' => 'choice',
 *         'instructions' => 'Which team should handle this?',
 *         'criteria' => ['billing' => 'Payments, refunds', 'technical' => 'Bugs, outages'],
 *     ],
 * ]);
 * $result['answers']['requests_refund']['noul']; // 0.97
 */
class JudgmentModule
{
    public function __construct(private Cencori $client)
    {
    }

    /**
     * @param string|array $state What to judge: text, or any JSON value.
     * @param array $questions Name => ['type' => ..., 'instructions' => ..., 'criteria' => ...]
     * @param string|null $model Any judgment model in the catalog; null uses the default.
     */
    public function judge(string|array $state, array $questions, ?string $model = null): array
    {
        if ($questions === []) {
            throw new \InvalidArgumentException('judgment->judge requires at least one question');
        }
        $body = ['state' => $state, 'questions' => $questions];
        if ($model !== null) {
            $body['model'] = $model;
        }
        return $this->client->request('/api/v1/judgments', 'POST', $body);
    }

    /** The judgment models, their pricing, and the question types they take. */
    public function listModels(): array
    {
        return $this->client->request('/api/v1/judgments', 'GET');
    }
}
