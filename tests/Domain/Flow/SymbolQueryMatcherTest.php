<?php

declare(strict_types=1);

namespace Tests\Domain\Flow;

use FlowEngine\Domain\Flow\SymbolQueryMatcher;
use PHPUnit\Framework\TestCase;

final class SymbolQueryMatcherTest extends TestCase
{
    public function test_matches_raw_text_case_insensitively(): void
    {
        $this->assertTrue(SymbolQueryMatcher::matches('UserController', 'App\\Http\\UserController'));
        $this->assertTrue(SymbolQueryMatcher::matches('user%2eservice', 'user%2Eservice.UserService', 'typescript'));
        $this->assertFalse(SymbolQueryMatcher::matches('orders', 'App\\Http\\UserController'));
    }

    public function test_matches_the_decoded_id(): void
    {
        $this->assertTrue(SymbolQueryMatcher::matches('user.service', 'user%2Eservice.UserService', 'typescript'));
        $this->assertTrue(SymbolQueryMatcher::matches('my-app', '~path~.cmd.my_2Dapp.Server', 'go'));
    }

    public function test_decoding_is_per_language(): void
    {
        $this->assertFalse(SymbolQueryMatcher::matches('report.final', 'report%2Efinal.Summary', 'php'));
        $this->assertTrue(SymbolQueryMatcher::matches('report.final', 'report%2Efinal.Summary', 'typescript'));
    }

    public function test_ignores_separators_and_case_between_naming_styles(): void
    {
        foreach (['verify-integrity', 'verify_integrity', 'verifyIntegrity', 'VERIFY INTEGRITY', 'verify.integrity'] as $query) {
            $this->assertTrue(SymbolQueryMatcher::matches($query, 'verifyIntegrity'), $query);
            $this->assertTrue(SymbolQueryMatcher::matches($query, 'verify_integrity'), $query);
        }
    }

    public function test_query_made_only_of_separators_matches_by_raw_text_only(): void
    {
        $this->assertFalse(SymbolQueryMatcher::matches('_', 'verifyIntegrity'));
        $this->assertFalse(SymbolQueryMatcher::matches('...', 'verifyIntegrity'));
        $this->assertTrue(SymbolQueryMatcher::matches('_', 'verify_integrity'));
    }

    public function test_empty_query_matches_nothing(): void
    {
        $this->assertFalse(SymbolQueryMatcher::matches('', 'anything'));
        $this->assertFalse(SymbolQueryMatcher::matches('   ', 'anything'));
    }
}
