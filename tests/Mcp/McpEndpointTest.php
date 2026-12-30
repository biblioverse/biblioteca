<?php

namespace App\Tests\Mcp;

use App\DataFixtures\UserFixture;
use App\Entity\McpToken;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

class McpEndpointTest extends WebTestCase
{
    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function rpc(KernelBrowser $client, string $token, string $method, array $params = [], ?string $session = null): array
    {
        $headers = [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ];
        if ($session !== null) {
            $headers['HTTP_MCP_SESSION_ID'] = $session;
        }
        $client->request(Request::METHOD_POST, '/mcp', server: $headers, content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR));
        $content = (string) $client->getResponse()->getContent();
        // Answers may come as a server-sent event
        if (preg_match('/^data: (.+)$/m', $content, $m) === 1) {
            $content = $m[1];
        }
        $data = json_decode($content, true);
        self::assertIsArray($data, $content);

        return $data;
    }

    public function testTokenLifecycleAndProtocol(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        // Without a token
        $client->request(Request::METHOD_POST, '/mcp', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);

        // Create a token on the profile page
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(UserInterface::class, $user);
        $client->loginUser($user);
        $client->request(Request::METHOD_GET, '/user/profile?tab=mcp');
        self::assertResponseIsSuccessful();
        $client->submitForm('Create a token', ['name' => 'Test client']);
        $crawler = $client->followRedirect();
        $token = (string) $crawler->filter('input[readonly]')->attr('value');
        self::assertSame(64, strlen($token));
        self::assertSelectorTextContains('body', 'claude mcp add --transport http biblioteca');

        // A wrong token is refused
        $client->request(Request::METHOD_POST, '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer nope', 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);

        $init = $this->rpc($client, $token, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'test', 'version' => '1.0'],
        ]);
        self::assertSame('biblioteca', $this->at($init, 'result.serverInfo.name'));
        $session = $client->getResponse()->headers->get('Mcp-Session-Id');

        $tools = $this->rpc($client, $token, 'tools/list', session: $session);
        $toolList = $this->at($tools, 'result.tools');
        $names = array_column(is_array($toolList) ? $toolList : [], 'name');
        foreach (['search_books', 'get_book', 'list_books_needing_work', 'list_tags', 'update_summary', 'update_tags', 'update_metadata', 'merge_tags', 'remove_tags', 'list_authors', 'merge_authors', 'list_series', 'merge_series', 'list_missing_books', 'add_missing_books', 'remove_missing_books'] as $name) {
            self::assertContains($name, $names);
        }

        $prompts = $this->rpc($client, $token, 'prompts/list', session: $session);
        $promptList = $this->at($prompts, 'result.prompts');
        $promptNames = array_column(is_array($promptList) ? $promptList : [], 'name');
        self::assertContains('write_summaries', $promptNames);
        self::assertContains('harmonize_tags', $promptNames);
        self::assertContains('harmonize_authors', $promptNames);
        self::assertContains('find_missing_books', $promptNames);

        $search = $this->rpc($client, $token, 'tools/call', ['name' => 'search_books', 'arguments' => ['query' => 'homer']], $session);
        self::assertStringContainsString('The Odyssey', json_encode($search['result'] ?? null, JSON_THROW_ON_ERROR));

        // Revoke
        $tokenEntity = static::getContainer()->get(EntityManagerInterface::class)->getRepository(McpToken::class)->findOneBy(['name' => 'Test client']);
        self::assertInstanceOf(McpToken::class, $tokenEntity);
        self::assertNotNull($tokenEntity->getLastUsedAt());
        $crawler = $client->request(Request::METHOD_GET, '/user/profile?tab=mcp');
        $client->submit($crawler->selectButton('Revoke')->form());
        $client->request(Request::METHOD_POST, '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * Value at a dotted path of a decoded answer.
     */
    private function at(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }
}
