<?php

namespace Tests\Unit\Chat;

use App\Chat\Tools\ChatToolRegistry;
use App\Chat\Tools\ListProjects;
use App\Chat\Tools\SearchKnowledge;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The provider-facing function-calling definition of a chat tool. What
 * matters is the wire format: strict providers (Mistral: "Invalid tool
 * schema: [] is not of type 'object'", HTTP 400) refuse a parameter set
 * serialized as a JSON array — which is what PHP makes of an empty one.
 */
class ChatToolDefinitionTest extends TestCase
{
    public function test_a_parameterless_tool_serializes_its_properties_as_an_empty_json_object(): void
    {
        $json = json_encode((new ListProjects)->definition());

        $this->assertStringContainsString('"properties":{}', $json);
        $this->assertStringNotContainsString('"properties":[]', $json);

        /** @var object{function: object{parameters: object{properties: object}}} $decoded */
        $decoded = json_decode($json);

        $this->assertInstanceOf(stdClass::class, $decoded->function->parameters->properties);
        $this->assertSame([], get_object_vars($decoded->function->parameters->properties));
    }

    public function test_every_whitelisted_tool_serializes_its_properties_as_a_json_object(): void
    {
        $tools = (new ChatToolRegistry)->all();

        $this->assertNotSame([], $tools);

        foreach ($tools as $tool) {
            $json = json_encode($tool->definition());

            /** @var object{function: object{parameters: object{properties: object}}} $decoded */
            $decoded = json_decode($json);

            $this->assertInstanceOf(
                stdClass::class,
                $decoded->function->parameters->properties,
                "{$tool->name()} must reach the provider with an object property set, got: {$json}",
            );
        }
    }

    public function test_a_tool_with_parameters_keeps_them_and_lifts_the_required_flags(): void
    {
        $definition = (new SearchKnowledge)->definition();

        $this->assertSame('search_knowledge', $definition['function']['name']);
        $this->assertSame(
            ['query', 'project_id', 'limit'],
            array_keys($definition['function']['parameters']['properties']),
        );
        $this->assertSame(['query'], $definition['function']['parameters']['required']);
        $this->assertArrayNotHasKey('required', $definition['function']['parameters']['properties']['query']);
    }
}
