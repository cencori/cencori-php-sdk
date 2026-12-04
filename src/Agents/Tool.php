<?php

namespace Cencori\Agents;

/**
 * A function the agent can call. It runs in your process, with your credentials and data;
 * Cencori only sees its name, arguments and result.
 *
 * The parameters come from the function's signature: typed parameters (string, int, float,
 * bool, array, nullable, defaults) and the docblock's @param descriptions. A parameter typed
 * RunContext receives the run context instead of a model argument.
 *
 * @example
 * $getOrder = Tool::fromCallable(
 *     /** Look up an order by id.
 *      * @param string $orderId The order number, like 1042. *\/
 *     fn (string $orderId) => $db->findOrder($orderId),
 *     name: 'get_order',
 * );
 *
 * $refund = Tool::fromCallable(fn (string $orderId, float $amount) => ..., name: 'refund',
 *     description: 'Refund an order.', needsApproval: true);
 */
final class Tool
{
    private const NAME_PATTERN = '/^[a-zA-Z0-9_-]{1,64}$/';

    /**
     * @param array $parameters JSON Schema of the arguments.
     * @param \Closure(RunContext, array): mixed $invoke runs the tool with decoded arguments.
     * @param bool|\Closure(RunContext, array, string): bool $needsApproval ask a human first; true also
     *        records the request and decision in your project's governance ledger.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $parameters,
        private \Closure $invoke,
        public readonly bool|\Closure $needsApproval = false,
        private ?\Closure $errorFunction = null,
    ) {
        if (!preg_match(self::NAME_PATTERN, $name)) {
            throw new \InvalidArgumentException("Tool name \"{$name}\" must be 1-64 letters, digits, _ or -.");
        }
    }

    /**
     * A tool from any callable. name defaults to the function's name, description to its
     * docblock summary, parameters to its signature (or pass a JSON Schema; the callable then
     * receives the arguments array).
     */
    public static function fromCallable(
        callable $fn,
        ?string $name = null,
        ?string $description = null,
        ?array $parameters = null,
        bool|callable $needsApproval = false,
        ?callable $errorFunction = null,
    ): self {
        $closure = \Closure::fromCallable($fn);
        $reflection = new \ReflectionFunction($closure);
        [$summary, $docs] = self::parseDocblock((string) $reflection->getDocComment());
        $toolName = $name ?? ($reflection->isClosure() ? '' : $reflection->getName());
        if ($toolName === '' || str_contains($toolName, '{closure')) {
            throw new \InvalidArgumentException('A closure tool needs a name: Tool::fromCallable($fn, name: "...")');
        }

        if ($parameters !== null) {
            $invoke = fn (RunContext $rc, array $args) => $closure($args, $rc);
            $schema = $parameters;
        } else {
            [$schema, $contextParam, $names, $required] = self::schemaOf($reflection, $docs);
            $invoke = function (RunContext $rc, array $args) use ($closure, $contextParam, $names, $required, $toolName) {
                foreach ($required as $param) {
                    if (!array_key_exists($param, $args)) {
                        throw new \InvalidArgumentException("missing argument \"{$param}\" for {$toolName}");
                    }
                }
                $call = array_intersect_key($args, array_flip($names));
                if ($contextParam !== null) {
                    $call[$contextParam] = $rc;
                }
                return $closure(...$call);
            };
        }
        $approval = is_callable($needsApproval) ? \Closure::fromCallable($needsApproval) : $needsApproval;
        return new self(
            $toolName,
            $description ?? ($summary !== '' ? $summary : "Calls {$toolName}."),
            $schema,
            \Closure::fromCallable($invoke),
            $approval,
            $errorFunction !== null ? \Closure::fromCallable($errorFunction) : null,
        );
    }

    /** A tool from a JSON Schema and a function fn(array $args, RunContext $rc): for tools built at runtime. */
    public static function fromSchema(string $name, string $description, array $parameters, callable $execute, bool|callable $needsApproval = false): self
    {
        $fn = \Closure::fromCallable($execute);
        return new self($name, $description, $parameters, fn (RunContext $rc, array $args) => $fn($args, $rc),
            is_callable($needsApproval) ? \Closure::fromCallable($needsApproval) : $needsApproval);
    }

    public function needsApprovalFor(RunContext $rc, string $arguments, string $callId): bool
    {
        if ($this->needsApproval === true) {
            return true;
        }
        if ($this->needsApproval instanceof \Closure) {
            try {
                return (bool) ($this->needsApproval)($rc, self::decode($arguments), $callId);
            } catch (\Throwable) {
                return false; // invalid arguments: invoke reports the error to the model
            }
        }
        return false;
    }

    /** Run the tool and return what the model sees. */
    public function invoke(RunContext $rc, string $arguments): string
    {
        try {
            return self::stringify(($this->invoke)($rc, self::decode($arguments)));
        } catch (\Throwable $error) {
            if ($this->errorFunction !== null) {
                return (string) ($this->errorFunction)($error, $rc);
            }
            return "Error running {$this->name}: {$error->getMessage()}";
        }
    }

    private static function decode(string $arguments): array
    {
        if (trim($arguments) === '') {
            return [];
        }
        $decoded = json_decode($arguments, true);
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('the arguments are not a JSON object');
        }
        return $decoded;
    }

    public static function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if ($value === null) {
            return '';
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? (string) print_r($value, true) : $json;
    }

    /** @return array{0: string, 1: array<string, string>} the summary and @param descriptions */
    private static function parseDocblock(string $doc): array
    {
        if ($doc === '') {
            return ['', []];
        }
        $lines = array_map(fn ($l) => trim(preg_replace('#^\s*(/\*\*|\*/|\*)\s?#', '', $l) ?? ''), explode("\n", $doc));
        $summary = [];
        $params = [];
        foreach ($lines as $line) {
            if (preg_match('/^@param\s+(?:\S+\s+)?\$(\w+)\s*(.*)$/', $line, $m)) {
                $params[$m[1]] = trim(preg_replace('#\*/$#', '', $m[2]) ?? '');
            } elseif (!str_starts_with($line, '@') && !$params && $line !== '') {
                $summary[] = $line;
            }
        }
        return [trim(implode(' ', $summary)), $params];
    }

    /** @return array{0: array, 1: ?string, 2: string[], 3: string[]} schema, context param, names, required */
    private static function schemaOf(\ReflectionFunction $fn, array $docs): array
    {
        $properties = [];
        $required = [];
        $names = [];
        $contextParam = null;
        foreach ($fn->getParameters() as $param) {
            $type = $param->getType();
            if ($type instanceof \ReflectionNamedType && $type->getName() === RunContext::class) {
                $contextParam = $param->getName();
                continue;
            }
            $names[] = $param->getName();
            $prop = self::typeSchema($type);
            if (isset($docs[$param->getName()]) && $docs[$param->getName()] !== '') {
                $prop['description'] = $docs[$param->getName()];
            }
            $properties[$param->getName()] = $prop ?: new \stdClass();
            if (!$param->isOptional() && !($type?->allowsNull() ?? false)) {
                $required[] = $param->getName();
            }
        }
        $schema = ['type' => 'object', 'properties' => $properties ?: new \stdClass(), 'additionalProperties' => false];
        if ($required) {
            $schema['required'] = $required;
        }
        return [$schema, $contextParam, $names, $required];
    }

    private static function typeSchema(?\ReflectionType $type): array
    {
        if ($type instanceof \ReflectionUnionType) {
            $options = array_values(array_filter(array_map(fn ($t) => self::typeSchema($t), $type->getTypes())));
            return count($options) === 1 ? $options[0] : ['anyOf' => $options];
        }
        if (!$type instanceof \ReflectionNamedType) {
            return [];
        }
        $schema = match ($type->getName()) {
            'string' => ['type' => 'string'],
            'int' => ['type' => 'integer'],
            'float' => ['type' => 'number'],
            'bool' => ['type' => 'boolean'],
            'array' => ['type' => 'array'],
            'null' => ['type' => 'null'],
            default => enum_exists($type->getName()) && is_subclass_of($type->getName(), \BackedEnum::class)
                ? ['enum' => array_map(fn ($c) => $c->value, $type->getName()::cases())]
                : [],
        };
        if ($type->allowsNull() && isset($schema['type']) && $schema['type'] !== 'null') {
            return ['anyOf' => [$schema, ['type' => 'null']]];
        }
        return $schema;
    }
}
