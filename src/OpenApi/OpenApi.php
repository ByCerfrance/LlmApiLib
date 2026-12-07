<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\OpenApi;

use Berlioz\Http\Message\Request;
use ByCerfrance\LlmApiLib\Tool\AbstractLazyToolCollection;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolName;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use cebe\openapi\spec\OpenApi as OpenApiSpec;
use cebe\openapi\spec\Operation;
use cebe\openapi\spec\Parameter;
use cebe\openapi\spec\PathItem;
use cebe\openapi\spec\Schema;
use JsonException;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use SensitiveParameter;

/**
 * OpenAPI client that discovers tools from an OpenAPI specification and executes REST calls.
 *
 * Requires the `devizzent/cebe-php-openapi` package to be installed.
 *
 * Usage:
 *
 *     use cebe\openapi\Reader;
 *     use cebe\openapi\ReferenceContext;
 *
 *     $spec = Reader::readFromJsonFile('https://api.example.com/openapi.json');
 *     $spec->resolveReferences(new ReferenceContext($spec, 'https://api.example.com/openapi.json'));
 *
 *     $openApi = new OpenApi(
 *         spec: $spec,
 *         client: $httpClient,
 *         baseUrl: 'https://api.example.com/v3',
 *     );
 *
 *     // Use directly or with filtering:
 *     $request->withTools($openApi);
 *     $request->withTools(new FilteredToolCollection($openApi, include: ['getPetById']));
 *
 * @see https://spec.openapis.org/oas/v3.1.0
 */
class OpenApi extends AbstractLazyToolCollection
{
    /** Header parameters that OpenAPI ignores: they are never offered to the model. */
    private const array RESERVED_HEADERS = ['authorization', 'accept', 'content-type'];

    private const array BODY_METHODS = ['POST', 'PUT', 'PATCH'];

    private string $resolvedBaseUrl;

    /**
     * @param OpenApiSpec $spec Parsed and $ref-resolved OpenAPI specification (via cebe/php-openapi)
     * @param ClientInterface $client PSR-18 HTTP client for executing API calls
     * @param array<string, string> $headers Additional HTTP headers (e.g. Authorization); they cannot be set by the model
     * @param string|null $baseUrl Override for servers[0].url (required when it is relative, useful for custom environments)
     */
    public function __construct(
        private readonly OpenApiSpec $spec,
        private readonly ClientInterface $client,
        #[SensitiveParameter]
        private readonly array $headers = [],
        private readonly ?string $baseUrl = null,
    ) {
    }

    /**
     * Call an API operation by its tool name.
     *
     * Dispatches arguments to path parameters, query parameters, header parameters
     * and request body based on the OpenAPI operation metadata.
     *
     * @param string $operationId Exposed tool name of the operation (ToolInterface::getName()): its operationId
     *                            with every character other than letters, digits, "_" and "-" replaced by "_",
     *                            truncated to 64 characters ("pets_list", not "pets.list")
     * @param array $arguments Arguments from the LLM tool call
     *
     * @return string Response body as string
     * @throws RuntimeException On unknown operation, HTTP or transport error, missing required parameters,
     *                          invalid parameter values or arguments that cannot be encoded as JSON
     */
    public function callOperation(string $operationId, array $arguments): string
    {
        return $this->sendOperation($operationId, $arguments, $arguments);
    }

    #[Override]
    public function execute(ToolCall $call): ToolResult
    {
        try {
            // Decoded as objects, so that nested empty objects are not sent as empty lists.
            $bodyArguments = (array)json_decode($call->getArgumentsJson(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw self::unencodableArguments($call->getName(), $exception);
        }
        $result = $this->sendOperation($call->getName(), $call->getArguments(), $bodyArguments);

        return new ToolResult(
            toolCallId: $call->getId(),
            content: $result,
        );
    }

    /**
     * @param array $arguments Arguments decoded as associative arrays, read for path, query and header parameters
     * @param array $bodyArguments The same arguments, whose values are encoded as they are in the JSON body
     */
    private function sendOperation(string $operationId, array $arguments, array $bodyArguments): string
    {
        $this->ensureInitialized();

        $tool = $this->get($operationId);

        if (!$tool instanceof OpenApiTool) {
            throw new RuntimeException(sprintf('Tool "%s" is not an OpenAPI tool', $operationId));
        }

        // 1. Path parameter substitution
        $path = $tool->getPath();

        foreach ($tool->getPathParams() as $name => $param) {
            if (!array_key_exists($name, $arguments)) {
                throw new RuntimeException(sprintf('Missing required path parameter: %s', $name));
            }

            $value = self::scalarToString($arguments[$name]);

            // rawurlencode() keeps dots: an empty or dot segment would make the URL target another resource.
            if (null === $value || in_array($value, ['', '.', '..'], true)) {
                throw new RuntimeException(sprintf('Invalid value for path parameter: %s', $name));
            }

            $path = str_replace('{' . $name . '}', rawurlencode($value), $path);
        }

        // 2. Query parameters
        $query = [];

        foreach ($tool->getQueryParams() as $name => $param) {
            if (array_key_exists($name, $arguments)) {
                $query[$name] = $arguments[$name];
            }
        }

        // 3. Header parameters
        $extraHeaders = [];

        foreach ($tool->getHeaderParams() as $name => $param) {
            if (!isset($arguments[$name])) {
                continue;
            }

            $value = self::scalarToString($arguments[$name]);

            if (null === $value || false !== strpbrk($value, "\r\n")) {
                throw new RuntimeException(sprintf('Invalid value for header parameter: %s', $name));
            }

            $extraHeaders[$name] = $value;
        }

        // 4. Build URL
        $url = rtrim($this->resolvedBaseUrl, '/') . $path;
        $queryString = self::buildQuery($query);

        if ('' !== $queryString) {
            $url .= '?' . $queryString;
        }

        // Configured headers win over the ones provided by the model
        $headers = $this->headers + $extraHeaders;

        // 5. Build body for POST/PUT/PATCH: the declared body properties, plus the remaining arguments
        // unless the body is closed
        $body = null;

        if (in_array($tool->getMethod(), self::BODY_METHODS, true)) {
            $bodySchema = $tool->getBodySchema();
            $declared = $bodySchema['properties'] ?? [];
            $closed = self::isClosedBody($tool->getMethod(), $bodySchema);
            $parameters = $tool->getPathParams() + $tool->getQueryParams() + $tool->getHeaderParams();

            $payload = array_filter(
                $bodyArguments,
                static fn (int|string $name): bool => array_key_exists($name, $declared)
                    || (!$closed && !array_key_exists($name, $parameters)),
                ARRAY_FILTER_USE_KEY,
            );

            if (!empty($payload)) {
                try {
                    $body = json_encode((object)$payload, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw self::unencodableArguments($operationId, $exception);
                }
                $headers['Content-Type'] = 'application/json';
            }
        }

        // 6. Send HTTP request
        $request = new Request(
            method: $tool->getMethod(),
            uri: $url,
            body: $body,
            headers: $headers,
        );

        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            // The client's message may hold the URL and its query: it is only kept as the previous exception.
            throw new RuntimeException(
                sprintf('OpenAPI request failed for operation "%s".', $operationId),
                previous: $exception,
            );
        }

        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException(
                sprintf(
                    'OpenAPI call "%s" failed (%d %s)',
                    $operationId,
                    $response->getStatusCode(),
                    $response->getReasonPhrase(),
                )
            );
        }

        return $response->getBody()->getContents();
    }

    private static function unencodableArguments(string $operationId, JsonException $exception): RuntimeException
    {
        return new RuntimeException(
            sprintf('Arguments of OpenAPI operation "%s" cannot be encoded as JSON.', $operationId),
            previous: $exception,
        );
    }

    private static function invalidOperation(string $method, string $path): RuntimeException
    {
        return new RuntimeException(
            sprintf('OpenAPI operation "%s %s" has an invalid definition.', strtoupper($method), $path)
        );
    }

    #[Override]
    protected function doInitialize(): void
    {
        $baseUrl = $this->baseUrl ?? $this->spec->servers[0]->url ?? '';
        $parts = is_string($baseUrl) ? parse_url($baseUrl) : false;

        if (!is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || !isset($parts['host'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new RuntimeException(
                'OpenAPI base URL must be an absolute http(s) URL without query or fragment; pass baseUrl.'
            );
        }

        $this->resolvedBaseUrl = $baseUrl;
        $this->tools = $this->parseOperations();
    }

    /**
     * Iterate the OpenAPI spec and create OpenApiTool instances for each operation.
     *
     * @return array<string, OpenApiTool>
     */
    private function parseOperations(): array
    {
        $methods = ['get', 'post', 'put', 'patch', 'delete'];
        $tools = [];

        // The model must not set a header that OpenAPI ignores or that is configured for every call.
        $reservedHeaders = [...self::RESERVED_HEADERS, ...array_keys(array_change_key_case($this->headers))];

        foreach ($this->spec->paths as $path => $pathItem) {
            if (!$pathItem instanceof PathItem) {
                continue;
            }

            $pathLevelParams = $pathItem->parameters ?? [];

            foreach ($methods as $method) {
                /** @var Operation|null $operation */
                $operation = $pathItem->$method;

                if (null === $operation) {
                    continue;
                }

                $operationId = $operation->operationId;

                if (null === $operationId || '' === $operationId) {
                    continue;
                }

                $operationParams = $operation->parameters ?? [];
                $description = $operation->summary ?? $operation->description ?? '';

                // The parser does not check the types of these values: a malformed one must not surface as a TypeError.
                if (!is_string($operationId) || !is_string($description)
                    || !self::areParameters($pathLevelParams) || !self::areParameters($operationParams)) {
                    throw self::invalidOperation($method, (string)$path);
                }

                // Merge path-level + operation-level parameters (operation overrides path-level by name+in)
                $mergedParams = $this->mergeParameters($pathLevelParams, $operationParams);

                // Classify by location
                $pathParams = [];
                $queryParams = [];
                $headerParams = [];

                foreach ($mergedParams as $param) {
                    if ('header' === $param->in && in_array(strtolower($param->name), $reservedHeaders, true)) {
                        continue;
                    }

                    $paramData = [
                        'schema' => $this->schemaToArray($param->schema),
                        'description' => $param->description ?? '',
                        'required' => $param->required ?? false,
                    ];

                    match ($param->in) {
                        'path' => $pathParams[$param->name] = $paramData,
                        'query' => $queryParams[$param->name] = $paramData,
                        'header' => $headerParams[$param->name] = $paramData,
                        default => null,
                    };
                }

                // Body schema (application/json only)
                $bodySchema = null;
                $requestBody = $operation->requestBody;

                if (null !== $requestBody) {
                    $jsonContent = $requestBody->content['application/json'] ?? null;

                    if (null !== $jsonContent && null !== $jsonContent->schema) {
                        if (!$jsonContent->schema instanceof Schema) {
                            throw self::invalidOperation($method, (string)$path);
                        }
                        $bodySchema = $this->schemaToArray($jsonContent->schema);

                        if (!is_array($bodySchema['properties'] ?? []) || !is_array($bodySchema['required'] ?? [])) {
                            throw self::invalidOperation($method, (string)$path);
                        }
                    }
                }

                // Build unified JSON Schema for the LLM
                $toolParams = $this->buildToolParameters(
                    $pathParams,
                    $queryParams,
                    $headerParams,
                    $bodySchema,
                    self::isClosedBody(strtoupper($method), $bodySchema),
                );

                // Providers reject a whole request when one tool name is outside ^[a-zA-Z0-9_-]{1,64}$.
                $name = ToolName::sanitize($operationId);

                if (isset($tools[$name])) {
                    throw new RuntimeException(sprintf('OpenAPI operations share the tool name "%s".', $name));
                }

                $tools[$name] = new OpenApiTool(
                    name: $name,
                    description: $description,
                    parameters: $toolParams,
                    server: $this,
                    method: strtoupper($method),
                    path: (string)$path,
                    pathParams: $pathParams,
                    queryParams: $queryParams,
                    headerParams: $headerParams,
                    bodySchema: $bodySchema,
                );
            }
        }

        return $tools;
    }

    /**
     * Whether discovery can read the parameters: resolved Parameter objects with a name, a location and typed fields.
     */
    private static function areParameters(mixed $parameters): bool
    {
        if (!is_array($parameters)) {
            return false;
        }

        foreach ($parameters as $param) {
            if (!$param instanceof Parameter || !is_string($param->name) || !is_string($param->in)
                || !is_string($param->description ?? '') || !(null === $param->schema || $param->schema instanceof Schema)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Merge path-level and operation-level parameters.
     *
     * Operation-level parameters override path-level parameters with the same name and location.
     *
     * @param Parameter[] $pathLevel
     * @param Parameter[] $operationLevel
     *
     * @return Parameter[]
     */
    private function mergeParameters(array $pathLevel, array $operationLevel): array
    {
        $merged = [];

        foreach ($pathLevel as $param) {
            $key = $param->name . ':' . $param->in;
            $merged[$key] = $param;
        }

        foreach ($operationLevel as $param) {
            $key = $param->name . ':' . $param->in;
            $merged[$key] = $param;
        }

        return array_values($merged);
    }

    /**
     * Build a unified JSON Schema for the LLM from all parameter sources.
     *
     * @param array<string, array> $pathParams
     * @param array<string, array> $queryParams
     * @param array<string, array> $headerParams
     * @param array|null $bodySchema
     * @param bool $closed Whether the arguments that the operation does not declare are refused
     *
     * @return array JSON Schema
     */
    private function buildToolParameters(
        array $pathParams,
        array $queryParams,
        array $headerParams,
        ?array $bodySchema,
        bool $closed,
    ): array {
        $properties = [];
        $required = [];

        foreach ([$pathParams, $queryParams, $headerParams] as $params) {
            foreach ($params as $name => $param) {
                $property = $param['schema'];

                if (!empty($param['description'])) {
                    $property['description'] = $param['description'];
                }
                $properties[$name] = $property;

                if (!empty($param['required'])) {
                    $required[] = $name;
                }
            }
        }

        // Merge body schema properties
        if (null !== $bodySchema && isset($bodySchema['properties'])) {
            foreach ($bodySchema['properties'] as $name => $schema) {
                $properties[$name] = $schema;
            }

            if (isset($bodySchema['required'])) {
                $required = [...$required, ...$bodySchema['required']];
            }
        }

        $result = ['type' => 'object'];

        if (!empty($properties)) {
            $result['properties'] = $properties;
        }

        if (!empty($required)) {
            $result['required'] = array_values(array_unique($required));
        }

        // Lets the arguments validator reject the properties that the body does not declare.
        if ($closed) {
            $result['additionalProperties'] = false;
        }

        return $result;
    }

    /**
     * Whether the JSON body only accepts the properties it declares.
     *
     * A schema is left open when it has no properties, or sets additionalProperties to true or to a schema.
     * Without a JSON body schema, a method that could carry a body accepts nothing: no body is sent.
     */
    private static function isClosedBody(string $method, ?array $bodySchema): bool
    {
        if (null === $bodySchema) {
            return in_array($method, self::BODY_METHODS, true);
        }

        return !empty($bodySchema['properties']) && false === ($bodySchema['additionalProperties'] ?? false);
    }

    /**
     * Serialize query parameters with the OpenAPI default style (form, exploded), percent-encoded per RFC 3986.
     *
     * @param array<array-key, mixed> $query
     */
    private static function buildQuery(array $query): string
    {
        $pairs = [];

        foreach ($query as $name => $value) {
            $values = is_array($value) && array_is_list($value) ? $value : [$value];
            $strings = array_map(self::scalarToString(...), $values);

            if (in_array(null, $strings, true)) {
                // Not a scalar nor a list of scalars: null is dropped, structures keep the bracket notation.
                $pairs[] = http_build_query([$name => $value], '', '&', PHP_QUERY_RFC3986);

                continue;
            }

            foreach ($strings as $string) {
                $pairs[] = rawurlencode((string)$name) . '=' . rawurlencode($string);
            }
        }

        return implode('&', array_filter($pairs, static fn (string $pair): bool => '' !== $pair));
    }

    /**
     * String form of a scalar in a URL or a header, or null when the value is not a scalar.
     */
    private static function scalarToString(mixed $value): ?string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string)$value,
            default => null,
        };
    }

    /**
     * Convert a cebe Schema object to a plain PHP array.
     *
     * @param Schema|null $schema
     *
     * @return array
     */
    private function schemaToArray(?Schema $schema): array
    {
        if (null === $schema) {
            return ['type' => 'string'];
        }

        $data = $schema->getSerializableData();

        return json_decode(json_encode($data), true);
    }
}
