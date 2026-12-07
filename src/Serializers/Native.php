<?php

namespace Laravel\SerializableClosure\Serializers;

use Closure;
use DateTimeInterface;
use Laravel\SerializableClosure\Contracts\Serializable;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Support\ClosureScope;
use Laravel\SerializableClosure\Support\ClosureStream;
use Laravel\SerializableClosure\Support\ReflectionClosure;
use Laravel\SerializableClosure\Support\SelfReference;
use Laravel\SerializableClosure\UnsignedSerializableClosure;
use ReflectionFunction;
use ReflectionObject;
use ReflectionProperty;
use UnitEnum;

class Native implements Serializable
{
    /**
     * Transform the use variables before serialization.
     *
     * @var \Closure|null
     */
    public static $transformUseVariables;

    /**
     * Resolve the use variables after unserialization.
     *
     * @var \Closure|null
     */
    public static $resolveUseVariables;

    /**
     * Uninvoked templates for capture-free expression closures.
     *
     * @var array<string, Closure|false>
     */
    private static $compiledTemplates = [];

    /**
     * The closure to be serialized/unserialized.
     *
     * @var \Closure
     */
    protected $closure;

    /**
     * The closure's reflection.
     *
     * @var \Laravel\SerializableClosure\Support\ReflectionClosure|null
     */
    protected $reflector;

    /**
     * The closure's code.
     *
     * @var array|null
     */
    protected $code;

    /**
     * The closure's reference.
     *
     * @var string|int
     */
    protected $reference;

    /**
     * The closure's scope.
     *
     * @var \Laravel\SerializableClosure\Support\ClosureScope|null
     */
    protected $scope;

    /**
     * The "key" that marks an array as recursive.
     */
    const ARRAY_RECURSIVE_KEY = 'LARAVEL_SERIALIZABLE_RECURSIVE_KEY';

    /**
     * Creates a new serializable closure instance.
     *
     * @param  \Closure  $closure
     * @return void
     */
    public function __construct(Closure $closure)
    {
        $this->closure = $closure;
    }

    /**
     * Resolve the closure with the given arguments.
     *
     * @return mixed
     */
    public function __invoke()
    {
        return call_user_func_array($this->closure, func_get_args());
    }

    /**
     * Gets the closure.
     *
     * @return \Closure
     */
    public function getClosure()
    {
        return $this->closure;
    }

    /**
     * Get the serializable representation of the closure.
     *
     * @return array
     */
    public function __serialize()
    {
        if ($this->scope === null) {
            $this->scope = new ClosureScope();
            $this->scope->toSerialize++;
        }

        $this->scope->serializations++;

        $scope = $object = null;
        $reflector = $this->getReflector();

        if ($reflector->isBindingRequired()) {
            $object = $reflector->getClosureThis();

            static::wrapClosures($object, $this->scope);
        }

        if ($scope = $reflector->getClosureScopeClass()) {
            if (! $scope->isAnonymous() || $reflector->isBindingRequired() || $reflector->isScopeRequired()) {
                $scope = $scope->name;
            } else {
                $scope = null;
            }
        }

        $this->reference = PHP_VERSION_ID >= 80600
            ? spl_object_id($this->closure)
            : spl_object_hash($this->closure);

        $this->scope[$this->closure] = $this;

        $use = $reflector->getUseVariables();

        if (static::$transformUseVariables) {
            $use = call_user_func(static::$transformUseVariables, $reflector->getUseVariables());
        }

        $code = $reflector->getCode();

        $this->mapByReference($use);

        $data = [
            'use' => $use,
            'function' => $code,
            'scope' => $scope,
            'this' => $object,
            'self' => $this->reference,
        ];

        if (! --$this->scope->serializations && ! --$this->scope->toSerialize) {
            $this->scope = null;
        }

        return $data;
    }

    /**
     * Restore the closure after serialization.
     *
     * @param  array  $data
     * @return void
     */
    public function __unserialize($data)
    {
        ClosureStream::register();

        $this->code = $data;
        unset($data);

        $this->code['objects'] = [];

        if ($this->code['use']) {
            $this->scope = new ClosureScope();

            if (static::$resolveUseVariables) {
                $this->code['use'] = call_user_func(static::$resolveUseVariables, $this->code['use']);
            }

            $this->mapPointers($this->code['use']);

            extract($this->code['use'], EXTR_OVERWRITE | EXTR_REFS);

            $this->scope = null;
        }

        $templateKey = $this->templateKey();
        $template = $templateKey === null ? null : (self::$compiledTemplates[$templateKey] ?? null);

        if ($template instanceof Closure) {
            $this->closure = $template->bindTo(null, $this->code['scope']);
        } else {
            $this->closure = include ClosureStream::STREAM_PROTO.'://'.$this->code['function'];

            if ($this->code['this'] === $this) {
                $this->code['this'] = null;
            }

            $this->closure = $this->closure->bindTo($this->code['this'], $this->code['scope']);

            if ($templateKey !== null && $template === null && count(self::$compiledTemplates) < 256) {
                self::$compiledTemplates[$templateKey] = false;

                if ($this->closure instanceof Closure && $this->isSimpleClosureExpression($this->code['function'])) {
                    $reflection = new ReflectionFunction($this->closure);

                    if ($reflection->getClosureThis() === null && $reflection->getStaticVariables() === []) {
                        self::$compiledTemplates[$templateKey] = $this->closure->bindTo(null, $this->code['scope']);
                    }
                }
            }
        }

        if (! empty($this->code['objects'])) {
            foreach ($this->code['objects'] as $item) {
                static::setPropertyValue(
                    $item['property'],
                    $item['instance'],
                    $item['object'] instanceof SerializableClosure || $item['object'] instanceof UnsignedSerializableClosure
                        ? $item['object']
                        : $item['object']->getClosure()
                );
            }
        }

        $this->code = $this->code['function'];
    }

    /**
     * Only cache immutable code with no serialized object or captured values.
     */
    private function templateKey(): ?string
    {
        $source = $this->code['function'];
        $scope = $this->code['scope'];

        if ($this::class !== self::class || $this->code['use'] !== [] || $this->code['objects'] !== [] ||
            $this->code['this'] !== null || ! is_string($source) || strlen($source) > 4096 ||
            (! str_starts_with($source, 'fn') && ! str_starts_with($source, 'static fn') &&
                ! str_starts_with($source, 'function') && ! str_starts_with($source, 'static function')) ||
            ($scope !== null && (! is_string($scope) || $scope === ''))) {
            return null;
        }

        return ($scope ?? '')."\0".$source;
    }

    /**
     * Limit reuse to a single expression, without default parameter values,
     * nested declarations or other compile-time state.
     */
    private function isSimpleClosureExpression(string $source): bool
    {
        $tokens = array_values(array_filter(token_get_all('<?php '.$source), static function ($token) {
            return ! is_array($token) || ! in_array($token[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
        }));

        if (($tokens[0][0] ?? null) === T_STATIC) {
            array_shift($tokens);
        }

        $kind = $tokens[0][0] ?? null;

        if (! in_array($kind, [T_FN, T_FUNCTION], true) || ($tokens[1] ?? null) !== '(') {
            return false;
        }

        $end = array_search(')', $tokens, true);

        if ($end === false) {
            return false;
        }

        foreach (array_slice($tokens, 2, $end - 2) as $token) {
            if ($token === '=' || $token === '(' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
                return false;
            }
        }

        $body = $end + 1;

        if (($tokens[$body] ?? null) === ':') {
            $body++;

            while (isset($tokens[$body]) &&
                $tokens[$body] !== '{' && ($tokens[$body][0] ?? null) !== T_DOUBLE_ARROW) {
                $body++;
            }
        }

        if ($kind === T_FN) {
            if (($tokens[$body][0] ?? null) !== T_DOUBLE_ARROW) {
                return false;
            }

            $expression = array_slice($tokens, $body + 1);
        } else {
            if (($tokens[$body] ?? null) !== '{' || ($tokens[$body + 1][0] ?? null) !== T_RETURN ||
                array_slice($tokens, -2) !== [';', '}']) {
                return false;
            }

            $expression = array_slice($tokens, $body + 2, -2);
        }

        foreach ($expression as $token) {
            if (is_array($token)) {
                if (($token[0] === T_VARIABLE && $token[1] === '$this') ||
                    in_array($token[0], [T_STRING_VARNAME, T_DOLLAR_OPEN_CURLY_BRACES,
                    T_FUNCTION, T_FN, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_HALT_COMPILER,
                    T_CLOSE_TAG, T_INLINE_HTML], true)) {
                    return false;
                }
            } elseif (in_array($token, [';', '{', '}'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ensures the given closures are serializable.
     *
     * @param  mixed  $data
     * @param  \Laravel\SerializableClosure\Support\ClosureScope  $storage
     * @return void
     */
    public static function wrapClosures(&$data, $storage)
    {
        if ($data instanceof Closure) {
            $data = new static($data);
        } elseif (is_array($data)) {
            if (isset($data[self::ARRAY_RECURSIVE_KEY])) {
                return;
            }

            $data[self::ARRAY_RECURSIVE_KEY] = true;

            foreach ($data as $key => &$value) {
                if ($key === self::ARRAY_RECURSIVE_KEY) {
                    continue;
                }
                static::wrapClosures($value, $storage);
            }

            unset($value);
            unset($data[self::ARRAY_RECURSIVE_KEY]);
        } elseif ($data instanceof \stdClass) {
            if (isset($storage[$data])) {
                $data = $storage[$data];

                return;
            }

            $data = $storage[$data] = clone $data;

            foreach ($data as &$value) {
                static::wrapClosures($value, $storage);
            }

            unset($value);
        } elseif (is_object($data) && ! $data instanceof static && ! $data instanceof UnitEnum) {
            if (isset($storage[$data])) {
                $data = $storage[$data];

                return;
            }

            $instance = $data;
            $reflection = new ReflectionObject($instance);

            if (! $reflection->isUserDefined() || static::hasInternalAncestry($reflection)) {
                $storage[$instance] = $data;

                return;
            }

            $storage[$instance] = $data = $reflection->newInstanceWithoutConstructor();

            do {
                if (! $reflection->isUserDefined()) {
                    break;
                }

                foreach ($reflection->getProperties() as $property) {
                    if ($property->isStatic() || ! $property->getDeclaringClass()->isUserDefined() || static::isVirtualProperty($property)) {
                        continue;
                    }

                    if (! $property->isInitialized($instance)) {
                        continue;
                    }

                    $value = static::getPropertyValue($property, $instance);

                    if (static::isClosureTypedProperty($property)) {
                        static::setPropertyValue($property, $data, $value);

                        continue;
                    }

                    if (is_array($value) || is_object($value)) {
                        static::wrapClosures($value, $storage);
                    }

                    static::setPropertyValue($property, $data, $value);
                }
            } while ($reflection = $reflection->getParentClass());
        }
    }

    /**
     * Gets the closure's reflector.
     *
     * @return \Laravel\SerializableClosure\Support\ReflectionClosure
     */
    public function getReflector()
    {
        if ($this->reflector === null) {
            $this->code = null;
            $this->reflector = new ReflectionClosure($this->closure);
        }

        return $this->reflector;
    }

    /**
     * Internal method used to map closure pointers.
     *
     * @param  mixed  $data
     * @return void
     */
    protected function mapPointers(&$data)
    {
        if ($data instanceof SerializableClosure || $data instanceof UnsignedSerializableClosure) {
            return;
        }

        $scope = $this->scope;

        if ($data instanceof static) {
            $data = &$data->closure;
        } elseif (is_array($data)) {
            if (isset($data[self::ARRAY_RECURSIVE_KEY])) {
                return;
            }

            $data[self::ARRAY_RECURSIVE_KEY] = true;

            foreach ($data as $key => &$value) {
                if ($key === self::ARRAY_RECURSIVE_KEY) {
                    continue;
                } elseif ($value instanceof static) {
                    $data[$key] = &$value->closure;
                } elseif ($value instanceof SelfReference && $value->hash === $this->code['self']) {
                    $data[$key] = &$this->closure;
                } else {
                    $this->mapPointers($value);
                }
            }

            unset($value);
            unset($data[self::ARRAY_RECURSIVE_KEY]);
        } elseif ($data instanceof \stdClass) {
            if (isset($scope[$data])) {
                return;
            }

            $scope[$data] = true;

            foreach ($data as $key => &$value) {
                if ($value instanceof SelfReference && $value->hash === $this->code['self']) {
                    $data->{$key} = &$this->closure;
                } elseif ($value instanceof static) {
                    $data->{$key} = &$value->closure;
                } elseif (is_array($value) || is_object($value)) {
                    $this->mapPointers($value);
                }
            }

            unset($value);
        } elseif (is_object($data) && ! ($data instanceof Closure)) {
            if (isset($scope[$data])) {
                return;
            }

            $scope[$data] = true;
            $reflection = new ReflectionObject($data);

            do {
                if (! $reflection->isUserDefined()) {
                    break;
                }

                foreach ($reflection->getProperties() as $property) {
                    if ($property->isStatic() || ! $property->getDeclaringClass()->isUserDefined() || static::isVirtualProperty($property)) {
                        continue;
                    }

                    if (! $property->isInitialized($data) || $property->isReadOnly()) {
                        continue;
                    }

                    $item = static::getPropertyValue($property, $data);

                    if ($item instanceof SerializableClosure || $item instanceof UnsignedSerializableClosure || ($item instanceof SelfReference && $item->hash === $this->code['self'])) {
                        $this->code['objects'][] = [
                            'instance' => $data,
                            'property' => $property,
                            'object' => $item instanceof SelfReference ? $this : $item,
                        ];
                    } elseif ($item instanceof static) {
                        static::setPropertyValue($property, $data, $item->closure);
                    } elseif (is_array($item) || is_object($item)) {
                        $this->mapPointers($item);
                        static::setPropertyValue($property, $data, $item);
                    }
                }
            } while ($reflection = $reflection->getParentClass());
        }
    }

    /**
     * Internal method used to map closures by reference.
     *
     * @param  mixed  $data
     * @return void
     */
    protected function mapByReference(&$data)
    {
        if ($data instanceof Closure) {
            if ($data === $this->closure) {
                $data = new SelfReference($this->reference);

                return;
            }

            if (isset($this->scope[$data])) {
                $data = $this->scope[$data];

                return;
            }

            $instance = new static($data);

            $instance->scope = $this->scope;

            $data = $this->scope[$data] = $instance;
        } elseif (is_array($data)) {
            if (isset($data[self::ARRAY_RECURSIVE_KEY])) {
                return;
            }

            $data[self::ARRAY_RECURSIVE_KEY] = true;

            foreach ($data as $key => &$value) {
                if ($key === self::ARRAY_RECURSIVE_KEY) {
                    continue;
                }

                $this->mapByReference($value);
            }

            unset($value);
            unset($data[self::ARRAY_RECURSIVE_KEY]);
        } elseif ($data instanceof \stdClass) {
            if (isset($this->scope[$data])) {
                $data = $this->scope[$data];

                return;
            }

            $instance = $data;
            $this->scope[$instance] = $data = clone $data;

            foreach ($data as &$value) {
                $this->mapByReference($value);
            }

            unset($value);
        } elseif (is_object($data) && ! $data instanceof SerializableClosure && ! $data instanceof UnsignedSerializableClosure) {
            if (isset($this->scope[$data])) {
                $data = $this->scope[$data];

                return;
            }

            $instance = $data;

            if ($data instanceof DateTimeInterface) {
                $this->scope[$instance] = $data;

                return;
            }

            if ($data instanceof UnitEnum) {
                $this->scope[$instance] = $data;

                return;
            }

            $reflection = new ReflectionObject($data);

            if (! $reflection->isUserDefined() || static::hasInternalAncestry($reflection)) {
                $this->scope[$instance] = $data;

                return;
            }

            $this->scope[$instance] = $data = $reflection->newInstanceWithoutConstructor();

            do {
                if (! $reflection->isUserDefined()) {
                    break;
                }

                foreach ($reflection->getProperties() as $property) {
                    if ($property->isStatic() || ! $property->getDeclaringClass()->isUserDefined() || static::isVirtualProperty($property)) {
                        continue;
                    }

                    if (! $property->isInitialized($instance) || ($property->isReadOnly() && $property->class !== $reflection->name)) {
                        continue;
                    }

                    $value = static::getPropertyValue($property, $instance);

                    if (static::isClosureTypedProperty($property)) {
                        static::setPropertyValue($property, $data, $value);

                        continue;
                    }

                    if (is_array($value) || is_object($value)) {
                        $this->mapByReference($value);
                    }

                    static::setPropertyValue($property, $data, $value);
                }
            } while ($reflection = $reflection->getParentClass());
        }
    }

    /**
     * Get the value of a property, bypassing hooks on PHP 8.4+.
     *
     * @param  \ReflectionProperty  $property
     * @param  object  $object
     * @return mixed
     */
    protected static function getPropertyValue(ReflectionProperty $property, object $object): mixed
    {
        return PHP_VERSION_ID >= 80400
            ? $property->getRawValue($object)
            : $property->getValue($object);
    }

    /**
     * Set the value of a property, bypassing hooks on PHP 8.4+.
     *
     * @param  \ReflectionProperty  $property
     * @param  object  $object
     * @param  mixed  $value
     * @return void
     */
    protected static function setPropertyValue(ReflectionProperty $property, object $object, mixed $value): void
    {
        PHP_VERSION_ID >= 80400
            ? $property->setRawValue($object, $value)
            : $property->setValue($object, $value);
    }

    /**
     * Determine if the class inherits from a PHP internal class.
     *
     * Instances of such classes carry internal state that
     * newInstanceWithoutConstructor() cannot rebuild (e.g. DateTime
     * subclasses like Carbon), so they must be kept as-is instead of
     * being reconstructed property by property.
     *
     * @param  \ReflectionObject  $reflection
     * @return bool
     */
    protected static function hasInternalAncestry(ReflectionObject $reflection): bool
    {
        $class = $reflection->getParentClass();

        while ($class !== false) {
            if ($class->isInternal()) {
                return true;
            }

            $class = $class->getParentClass();
        }

        return false;
    }

    /**
     * Determine is virtual property.
     *
     * @param  \ReflectionProperty  $property
     * @return bool
     */
    protected static function isVirtualProperty(ReflectionProperty $property): bool
    {
        return method_exists($property, 'isVirtual') && $property->isVirtual();
    }

    /**
     * Determine if property is typed as Closure.
     *
     * @param  \ReflectionProperty  $property
     * @return bool
     */
    protected static function isClosureTypedProperty(ReflectionProperty $property): bool
    {
        $type = $property->getType();

        if ($type instanceof \ReflectionNamedType) {
            return $type->getName() === 'Closure';
        }

        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            foreach ($type->getTypes() as $t) {
                if ($t instanceof \ReflectionNamedType && $t->getName() === 'Closure') {
                    return true;
                }
            }
        }

        return false;
    }
}
