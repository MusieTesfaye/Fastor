<?php

namespace Tests\Unit;

use CuyZ\Valinor\Mapper\MappingError;
use CuyZ\Valinor\MapperBuilder;
use Fastor\Validation\Hydrator;

enum Color: string
{
    case Red = 'red';
    case One = '1';
}

class Inner
{
    public function __construct(public string $city, public ?int $zip) {}
}

class Everything
{
    public int $i;
    public float $f = 0.5;
    public string $s = 'x';
    public bool $b = false;
    public ?int $n = null;
    public array $a = [];
    public mixed $m = null;
    public Color $c = Color::Red;
    public ?Inner $o = null;
}

class Single
{
    public string $only;
}

class Documented
{
    /** @var non-empty-string */
    public string $s;
}

class ReadonlyProps
{
    public readonly int $i;
}

/** The fast path must agree with Valinor on everything that it accepts. */
class HydratorTest
{
    public function testAgreesWithValinor()
    {
        $values = [0, 1, -5, 1.5, 2.0, '', '0', '1', '5', '05', ' 5', '5 ', '1.5', '1e3', 'true', 'false', 'yes', 'on', 'red', 'x',
            true, false, null, [], [1], ['city' => 'x', 'zip' => 1], ['city' => 'x', 'zip' => null], ['city' => 'x'], ['city' => 1, 'zip' => '1']];
        $sources = [[], ['i' => 1], ['only' => 'x'], ['only' => 1], ['nope' => 'x'], ['x']];
        foreach (['i', 'f', 's', 'b', 'n', 'a', 'm', 'c', 'o'] as $key) {
            foreach ($values as $value) {
                $sources[] = [$key => $value] + ['i' => 3, 'unknown' => 1];
            }
        }

        $builder = new MapperBuilder()->allowSuperfluousKeys()->allowPermissiveTypes();
        $accepted = 0;
        foreach ([false, true] as $cast) {
            $hydrator = new Hydrator();
            $valinor = ($cast ? $builder->allowScalarValueCasting() : $builder)->mapper();
            foreach ([Everything::class, Inner::class, Single::class] as $class) {
                foreach ([...$sources, ...$values] as $source) {
                    if (!is_array($source) || ($fast = $hydrator->hydrate($class, $source, $cast)) === null) {
                        continue;
                    }
                    $accepted++;
                    try {
                        $slow = $valinor->map($class, $source);
                    } catch (MappingError) {
                        $slow = null;
                    }
                    if (serialize($fast) !== serialize($slow)) {
                        throw new \Exception("$class, cast " . var_export($cast, true) . ': ' . json_encode($source)
                            . ' gives ' . json_encode($fast) . ' but Valinor gives ' . json_encode($slow));
                    }
                }
            }
        }
        if ($accepted < 100) {
            throw new \Exception("The fast path is hardly used: $accepted");
        }
    }

    public function testLeavesTheRestToValinor()
    {
        foreach ([Documented::class => ['s' => ''], ReadonlyProps::class => ['i' => 1]] as $class => $source) {
            if (new Hydrator()->hydrate($class, $source, false) !== null) {
                throw new \Exception("$class should not use the fast path");
            }
        }
    }

    public function run()
    {
        $this->testAgreesWithValinor();
        $this->testLeavesTheRestToValinor();
        echo "PASSED\n";
    }
}
