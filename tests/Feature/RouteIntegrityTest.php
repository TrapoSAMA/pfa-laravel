<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\RouteIntegrity;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RouteIntegrityTest extends TestCase
{
    public function test_bulk_selection_is_evaluated_once_per_source(): void
    {
        $targets = ['one@example.test', 'two@example.test'];
        $row = ['goto' => $targets, 'active' => 1, '_can_delete' => 1, '_can_edit' => 1];
        self::assertSame('remove_destination', RouteIntegrity::plan($row, [$targets[0]], false)['action']);
        self::assertSame('delete_alias', RouteIntegrity::plan($row, $targets, false)['action']);
        self::assertSame('restore_local_delivery', RouteIntegrity::plan($row, $targets, true)['action']);
        self::assertSame('remove_destination', RouteIntegrity::plan($row + ['goto_mailbox' => 1], $targets, true)['action']);
        self::assertSame('review', RouteIntegrity::plan($row + ['on_vacation' => 1], $targets, false)['action']);
        $row['_can_edit'] = 0;
        self::assertFalse(RouteIntegrity::plan($row, $targets, true)['permitted']);
    }

    public function test_default_selection_and_explicit_retention_are_distinct(): void
    {
        $routes = [
            'list@example.test' => ['permitted' => true, 'action' => 'remove_destination'],
            'locked@example.test' => ['permitted' => false, 'action' => 'review'],
            '@example.test' => ['permitted' => true, 'action' => 'delete_alias'],
        ];
        self::assertSame(['list@example.test' => 'remove_destination', '@example.test' => 'delete_alias'],
            RouteIntegrity::selectedActions($routes));
        self::assertSame([], RouteIntegrity::selectedActions($routes, []));
        self::assertSame(['list@example.test' => 'remove_destination'],
            RouteIntegrity::selectedActions($routes, ['list@example.test']));
    }

    public function test_unavailable_and_malformed_selections_fail_without_disclosing_sources(): void
    {
        $routes = [
            'list@example.test' => ['permitted' => true, 'action' => 'remove_destination'],
            'locked@example.test' => ['permitted' => false, 'action' => 'review'],
        ];
        foreach (['locked@example.test', 'hidden@other.test', 'list@example.test', ['nested']] as $invalid) {
            try {
                RouteIntegrity::selectedActions($routes, ['list@example.test', $invalid]);
                self::fail('Unexpectedly accepted an invalid selection.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('Invalid route selection.', $error->getMessage());
            }
        }
    }

    public function test_missing_selection_cannot_be_planned(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RouteIntegrity::plan(['goto' => ['one@example.test']], ['missing@example.test'], false);
    }
}
