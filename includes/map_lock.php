<?php
/**
 * Map lock (Map Manager's Lock button): while on, the campus map can't be changed by anyone, so nothing gets dragged or
 * edited by accident. Blocked: the fence, map area and path, buildings & roads, safety places (add, move, edit, delete),
 * saved emergency setups, and Occupancy's building areas. Still allowed, because they're needed in a real emergency:
 * starting / ending emergency mode, applying a saved setup, and marking or clearing danger areas.
 * Kept in system_settings as "<unix time>|<who>" while locked, empty when unlocked.
 */

const MAP_LOCK_SETTING = 'map.locked';
const MAP_LOCK_MESSAGE = 'The map is locked. Unlock it at the top of the Map Manager to make changes.';
/** Map Manager actions the lock blocks (emergency mode, presets being applied and danger areas stay allowed). */
const MAP_LOCKED_ACTIONS = ['save_marker', 'move_marker', 'delete_marker', 'save_fence', 'delete_fence', 'save_osm_data', 'save_preset', 'delete_preset', 'default_preset'];

/** ['at' => unix, 'by' => username] while locked, or null. */
function map_lock_state(mysqli $conn): ?array
{
    $row = $conn->query("SELECT value FROM system_settings WHERE name = '" . MAP_LOCK_SETTING . "'")->fetch_assoc();
    $value = (string) ($row['value'] ?? '');
    if ($value === '') return null;
    [$at, $by] = array_pad(explode('|', $value, 2), 2, '');
    return ['at' => (int) $at, 'by' => $by];
}

function map_lock_set(mysqli $conn, bool $locked, string $by): void
{
    $name = MAP_LOCK_SETTING;
    $value = $locked ? time() . '|' . mb_substr($by, 0, 80) : '';
    $stmt = $conn->prepare('INSERT INTO system_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->bind_param('ss', $name, $value);
    $stmt->execute();
    $stmt->close();
}
