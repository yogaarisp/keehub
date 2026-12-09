<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\AgentMcpService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class McpController extends ApiController
{
    public function __construct(private readonly AgentMcpService $mcpService) {}

    /**
     * REST discovery endpoint listing all MCP tools in standard KeeHub API envelope.
     */
    public function tools(): JsonResponse
    {
        $tools = $this->mcpService->toolDefinitions();

        return $this->successResponse(
            data: [
                'server' => [
                    'name' => AgentMcpService::SERVER_NAME,
                    'version' => AgentMcpService::SERVER_VERSION,
                    'protocol_versions' => AgentMcpService::SUPPORTED_PROTOCOL_VERSIONS,
                ],
                'tools' => $tools,
            ],
            message: 'MCP tools retrieved successfully.',
            meta: [
                'tool_count' => count($tools),
            ],
        );
    }

    /**
     * REST direct tool execution endpoint in standard KeeHub API envelope.
     */
    public function callTool(Request $request, string $tool): JsonResponse
    {
        if (! $this->mcpService->hasTool($tool)) {
            throw new NotFoundHttpException("MCP tool [{$tool}] not found.");
        }

        $arguments = $request->input('arguments', $request->all());
        if (! is_array($arguments)) {
            $arguments = [];
        }

        $result = $this->mcpService->executeTool($tool, $arguments);

        return $this->successResponse(
            data: $result,
            message: "MCP tool [{$tool}] executed successfully.",
            meta: [
                'tool' => $tool,
            ],
        );
    }

    /**
     * Standard MCP Streamable HTTP JSON-RPC 2.0 endpoint.
     */
    public function handle(Request $request): JsonResponse|Response
    {
        $payload = $request->json()->all();

        if (($payload['jsonrpc'] ?? null) !== '2.0' || ! isset($payload['method']) || ! is_string($payload['method'])) {
            return $this->jsonRpcError(
                id: $payload['id'] ?? null,
                code: -32600,
                message: 'Invalid Request. Expected JSON-RPC 2.0 payload.',
            );
        }

        $method = $payload['method'];
        $id = $payload['id'] ?? null;
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];

        if (str_starts_with($method, 'notifications/')) {
            return response()->noContent(202);
        }

        return match ($method) {
            'initialize' => $this->handleInitialize($id, $params),
            'ping' => $this->jsonRpcSuccess($id, (object) []),
            'tools/list' => $this->jsonRpcSuccess($id, [
                'tools' => $this->mcpService->toolDefinitions(),
            ]),
            'tools/call' => $this->handleJsonRpcToolCall($id, $params),
            default => $this->jsonRpcError($id, -32601, "Method not found: {$method}"),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function handleInitialize(mixed $id, array $params): JsonResponse
    {
        $clientVersion = (string) ($params['protocolVersion'] ?? '');
        $negotiatedVersion = in_array($clientVersion, AgentMcpService::SUPPORTED_PROTOCOL_VERSIONS, true)
            ? $clientVersion
            : AgentMcpService::SUPPORTED_PROTOCOL_VERSIONS[0];

        return $this->jsonRpcSuccess($id, [
            'protocolVersion' => $negotiatedVersion,
            'capabilities' => [
                'tools' => [
                    'listChanged' => false,
                ],
            ],
            'serverInfo' => [
                'name' => AgentMcpService::SERVER_NAME,
                'version' => AgentMcpService::SERVER_VERSION,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function handleJsonRpcToolCall(mixed $id, array $params): JsonResponse
    {
        $toolName = (string) ($params['name'] ?? '');
        if ($toolName === '' || ! $this->mcpService->hasTool($toolName)) {
            return $this->jsonRpcError($id, -32602, "Unknown tool: {$toolName}");
        }

        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        try {
            $result = $this->mcpService->executeTool($toolName, $arguments);

            return $this->jsonRpcSuccess($id, [
                'content' => [
                    [
                        'type' => 'text',
                        'text' => (string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ],
                ],
                'structuredContent' => $result,
                'isError' => false,
            ]);
        } catch (ValidationException $e) {
            return $this->jsonRpcToolError($id, $e->getMessage(), [
                'errors' => $e->errors(),
            ]);
        } catch (ModelNotFoundException) {
            return $this->jsonRpcToolError($id, 'Data tidak ditemukan.');
        } catch (\DomainException $e) {
            return $this->jsonRpcToolError($id, $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->jsonRpcToolError($id, 'Internal error executing tool.');
        }
    }

    private function jsonRpcSuccess(mixed $id, mixed $result): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ]);
    }

    private function jsonRpcError(mixed $id, int $code, string $message): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function jsonRpcToolError(mixed $id, string $message, array $details = []): JsonResponse
    {
        $payload = array_merge(['error' => $message], $details);

        return $this->jsonRpcSuccess($id, [
            'content' => [
                [
                    'type' => 'text',
                    'text' => (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
                ],
            ],
            'isError' => true,
        ]);
    }
}
