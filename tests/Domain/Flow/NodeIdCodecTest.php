<?php

declare(strict_types=1);

namespace Tests\Domain\Flow;

use FlowEngine\Domain\Flow\NodeIdCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NodeIdCodecTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function awkwardSegments(): array
    {
        return [
            'plain'                    => ['helpers'],
            'dot in file name'         => ['user.service'],
            'literal percent'          => ['100%'],
            'literal %2E in the name'  => ['report%2Efinal'],
            'tilde'                    => ['~path~'],
            'underscore'               => ['my_module'],
            'literal _2F in the name'  => ['legacy_2Fdir'],
            'slash'                    => ['a/b'],
            'dash and space'           => ['my-app v2'],
            'utf8'                     => ['relatório'],
            'empty'                    => [''],
        ];
    }

    #[DataProvider('awkwardSegments')]
    public function test_typescript_segment_round_trips(string $segment): void
    {
        $encoded = NodeIdCodec::encodeTypeScriptSegment($segment);

        $this->assertSame($segment, NodeIdCodec::decodeTypeScriptSegment($encoded));
        $this->assertStringNotContainsString('.', $encoded, 'a dot would read as a module separator');
        $this->assertStringNotContainsString('/', $encoded);
    }

    #[DataProvider('awkwardSegments')]
    public function test_go_segment_round_trips(string $segment): void
    {
        if ($segment === '') {
            // Legacy GoParser format: '' (and '0') encode as '_', so they do not round-trip.
            // See test_go_segment_keeps_the_original_encoding_for_empty_and_zero.
            $this->assertSame('_', NodeIdCodec::encodeGoSegment($segment));
            return;
        }

        $encoded = NodeIdCodec::encodeGoSegment($segment);

        $this->assertSame($segment, NodeIdCodec::decodeGoSegment($encoded));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]*$/', $encoded);
    }

    public function test_typescript_encoding_keeps_the_id_format(): void
    {
        $this->assertSame('user%2Eservice', NodeIdCodec::encodeTypeScriptSegment('user.service'));
        $this->assertSame('a%2Fb%7E%25', NodeIdCodec::encodeTypeScriptSegment('a/b~%'));
        $this->assertSame('%252E', NodeIdCodec::encodeTypeScriptSegment('%2E'));
    }

    public function test_typescript_decode_accepts_lowercase_hex(): void
    {
        $this->assertSame('user.service', NodeIdCodec::decodeTypeScriptSegment('user%2eservice'));
    }

    public function test_go_encoding_keeps_the_id_format(): void
    {
        $this->assertSame('my_2Dapp', NodeIdCodec::encodeGoSegment('my-app'));
        $this->assertSame('a_5Fb', NodeIdCodec::encodeGoSegment('a_b'));
    }

    public function test_go_module_encodes_path_and_package_suffix(): void
    {
        $this->assertSame('~path~.cmd.my_2Dapp', NodeIdCodec::encodeGoModule(['cmd', 'my-app']));
        $this->assertSame('~path~.internal.users@api', NodeIdCodec::encodeGoModule(['internal', 'users'], 'api'));
        $this->assertSame('~path~.cmd.my-app@main', NodeIdCodec::decodeGoModule('~path~.cmd.my_2Dapp@main'));
    }

    public function test_decode_for_language_only_touches_languages_that_encode(): void
    {
        $this->assertSame('user.service.UserService', NodeIdCodec::decodeForLanguage('typescript', 'user%2Eservice.UserService'));
        $this->assertSame('user.service.UserService', NodeIdCodec::decodeForLanguage('javascript', 'user%2Eservice.UserService'));
        $this->assertSame('~path~.my-app.Server', NodeIdCodec::decodeForLanguage('go', '~path~.my_2Dapp.Server'));
        $this->assertSame('App\\Job_2F', NodeIdCodec::decodeForLanguage('php', 'App\\Job_2F'));
        $this->assertSame('mod_2Fx%2E', NodeIdCodec::decodeForLanguage('python', 'mod_2Fx%2E'));
        $this->assertSame('x%2E', NodeIdCodec::decodeForLanguage(null, 'x%2E'));
    }

    public function test_go_segment_keeps_the_original_encoding_for_empty_and_zero(): void
    {
        $this->assertSame('_', \FlowEngine\Domain\Flow\NodeIdCodec::encodeGoSegment(''));
        $this->assertSame('_', \FlowEngine\Domain\Flow\NodeIdCodec::encodeGoSegment('0'));
        $this->assertSame('v1', \FlowEngine\Domain\Flow\NodeIdCodec::encodeGoSegment('v1'));
    }
}
