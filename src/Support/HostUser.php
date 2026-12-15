<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use InvalidArgumentException;
use ReflectionClass;

final readonly class HostUser
{
    public function __construct(
        private Repository $config,
        private DatabaseManager $database,
    ) {}

    public function model(): Model&Authenticatable
    {
        $class = $this->config->get('timesheet.user_model');

        if ($class === null) {
            $guard = $this->config->get('timesheet.guard') ?? $this->config->get('auth.defaults.guard');
            $provider = is_string($guard) ? $this->config->get("auth.guards.{$guard}.provider") : null;

            if (is_string($provider) && $this->config->get("auth.providers.{$provider}.driver") === 'eloquent') {
                $class = $this->config->get("auth.providers.{$provider}.model");
            }
        }

        if (! is_string($class) || ! is_subclass_of($class, Model::class) || ! is_subclass_of($class, Authenticatable::class)) {
            throw new InvalidArgumentException('Configure an Eloquent authenticatable timesheet user model or guard.');
        }

        if (! (new ReflectionClass($class))->isInstantiable()) {
            throw new InvalidArgumentException('The timesheet user model must be instantiable.');
        }

        $model = new $class;

        if (! in_array($model->getKeyType(), ['int', 'integer'], true)) {
            throw new InvalidArgumentException('The timesheet user model must have an integer key.');
        }

        if ($model->getAuthIdentifierName() !== $model->getKeyName()) {
            throw new InvalidArgumentException('The host authentication identifier must be the model primary key.');
        }

        if ($model->getConnection() !== $this->database->connection()) {
            throw new InvalidArgumentException('The timesheet user model must use the package database connection.');
        }

        return $model;
    }

    public static function label(Model $user): string
    {
        $attributes = $user->getAttributes();

        foreach (['name', 'email'] as $column) {
            $value = $attributes[$column] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return '#'.$user->getKey();
    }

    /**
     * @return array{table: string, key: string, type: string, unsigned: bool}
     */
    public function foreignKeyDefinition(): array
    {
        $model = $this->model();
        $schema = $this->database->connection()->getSchemaBuilder();
        $table = $model->getTable();
        $key = $model->getKeyName();

        if (! $schema->hasIndex($table, [$key], 'primary')) {
            throw new InvalidArgumentException('The timesheet user key must be the host table primary key.');
        }

        foreach ($schema->getColumns($table) as $column) {
            if ($column['name'] !== $key) {
                continue;
            }

            $type = match ($column['type_name']) {
                'int', 'integer' => 'integer',
                'tinyint' => 'tinyInteger',
                'smallint' => 'smallInteger',
                'mediumint' => 'mediumInteger',
                'bigint' => 'bigInteger',
                default => throw new InvalidArgumentException('The host database user key must be an integer column.'),
            };

            return [
                'table' => $table,
                'key' => $key,
                'type' => $type,
                'unsigned' => str_contains($column['type'], 'unsigned'),
            ];
        }

        throw new InvalidArgumentException('The configured timesheet user key column does not exist.');
    }

    /** @param array{table: string, key: string, type: string, unsigned: bool} $definition */
    public function addForeignKey(
        Blueprint $table,
        array $definition,
        string $column,
        string $constraint,
        bool $nullable = false,
    ): void {
        $table->addColumn($definition['type'], $column, [
            'unsigned' => $definition['unsigned'],
            'nullable' => $nullable,
        ]);

        $table->foreign($column, $constraint)->references($definition['key'])->on($definition['table'])->restrictOnDelete();
    }
}
