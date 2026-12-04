<?php

namespace Tests\PhpStan;

use Pest\PendingCalls\TestCall;
use PHPStan\Analyser\OutOfClassScope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\MethodsClassReflectionExtension;
use PHPStan\Reflection\ReflectionProvider;
use Tests\TestCase;

/**
 * Pest declares the closure of it()/test() bound to its TestCall proxy
 * (`@param-closure-this TestCall`); at runtime `$this` is the project's
 * test case. The proxy answers with the test case's methods, so the
 * Laravel HTTP helpers stay typed inside Pest closures and higher-order
 * chains — a typo in a chain is still reported.
 */
final readonly class TestCallProxiesTestCase implements MethodsClassReflectionExtension
{
    public function __construct(private ReflectionProvider $reflectionProvider) {}

    public function hasMethod(ClassReflection $classReflection, string $methodName): bool
    {
        return $classReflection->getName() === TestCall::class
            && $this->testCase()->hasMethod($methodName);
    }

    public function getMethod(ClassReflection $classReflection, string $methodName): MethodReflection
    {
        return $this->testCase()->getMethod($methodName, new OutOfClassScope);
    }

    private function testCase(): ClassReflection
    {
        return $this->reflectionProvider->getClass(TestCase::class);
    }
}
