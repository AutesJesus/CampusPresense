<?php
/**
 * Departments and the programs (courses) people choose from at sign-up, in their profile and on the Users page.
 * A student's department_course is the program's short name (e.g. "BSIT", "BSEd – Mathematics"); an employee's
 * is their department. Administrators add or remove programs on the Users page ("Programs").
 */

/** First-run list (the campus's current offerings): [department, full name, short name]. */
const PROGRAMS_DEFAULT = [
    ['Computer Studies', 'Bachelor of Science in Information Technology (BSIT)', 'BSIT'],
    ['Teacher Education', 'Bachelor of Elementary Education (BEEd)', 'BEEd'],
    ['Teacher Education', 'Bachelor of Secondary Education (BSEd) – Mathematics', 'BSEd – Mathematics'],
    ['Teacher Education', 'Bachelor of Secondary Education (BSEd) – Science', 'BSEd – Science'],
    ['Teacher Education', 'Bachelor of Physical Education (BPEd)', 'BPEd'],
    ['Teacher Education', 'Bachelor of Technical-Vocational Teacher Education (BTVTEd)', 'BTVTEd'],
    ['Teacher Education', 'Diploma in Teaching Secondary (DTS)', 'DTS'],
    ['Business Management', 'Bachelor of Science in Hospitality Management (BSHM)', 'BSHM'],
    ['Engineering', 'Bachelor of Science in Civil Engineering (BSCE)', 'BSCE'],
    ['Engineering', 'Bachelor of Science in Electrical Engineering (BSEE)', 'BSEE'],
    ['Engineering', 'Bachelor of Science in Mechanical Engineering (BSME)', 'BSME'],
    ['Industrial Technology', 'Bachelor of Industrial Technology (BIT) – Culinary Arts', 'BIT – Culinary Arts'],
    ['Industrial Technology', 'Bachelor of Industrial Technology (BIT) – Electronics', 'BIT – Electronics'],
];
/** For employees who don't belong to an academic department (registrar, security, offices…). */
const PROGRAMS_OFFICE = 'Campus offices & administration';

/** Programs grouped by department, in the order they were added: ['Engineering' => [['id','name','code'], …], …]. */
function programs_by_department(mysqli $conn): array
{
    $groups = [];
    foreach ($conn->query('SELECT id, department, name, code FROM campus_programs ORDER BY id')->fetch_all(MYSQLI_ASSOC) as $row) {
        $groups[$row['department']][] = ['id' => (int) $row['id'], 'name' => $row['name'], 'code' => $row['code']];
    }
    return $groups;
}

/** Adds a program. Returns null when saved, or what's wrong (for the admin). */
function program_add(mysqli $conn, string $department, string $name, string $code): ?string
{
    $department = trim(preg_replace('/\s+/u', ' ', $department));
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    $code = trim(preg_replace('/\s+/u', ' ', $code));
    if ($department === '' || $name === '' || $code === '') return 'Fill in the department, the program name and its short name.';
    if (mb_strlen($department) > 80 || mb_strlen($name) > 150 || mb_strlen($code) > 60) return 'Keep the department under 80 characters, the name under 150 and the short name under 60.';
    if (strcasecmp($department, PROGRAMS_OFFICE) === 0) return 'Choose an academic department for programs.';
    $stmt = $conn->prepare('SELECT id FROM campus_programs WHERE code = ? OR name = ? LIMIT 1');
    $stmt->bind_param('ss', $code, $name);
    $stmt->execute();
    $exists = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($exists) return 'That program (or its short name) is already on the list.';
    $insert = $conn->prepare('INSERT INTO campus_programs (department, name, code) VALUES (?, ?, ?)');
    $insert->bind_param('sss', $department, $name, $code);
    $insert->execute();
    $insert->close();
    return null;
}

/** How many active accounts have each program / department saved: ['BSIT' => 42, 'Engineering' => 3, …]. */
function program_member_counts(mysqli $conn): array
{
    $counts = [];
    foreach ($conn->query("SELECT department_course, COUNT(*) AS n FROM users WHERE deleted_at IS NULL AND department_course <> '' GROUP BY department_course") as $row) {
        $counts[$row['department_course']] = (int) $row['n'];
    }
    return $counts;
}

/** Departments an employee can pick: every academic department plus campus offices. */
function programs_departments(mysqli $conn): array
{
    return array_merge(array_keys(programs_by_department($conn)), [PROGRAMS_OFFICE]);
}

/**
 * Whether $value is on the list for this role ('student' → a program's short name, 'employee' → a department,
 * 'any' → either). $current (the person's saved value) is also accepted, so older free-typed values still save.
 */
function program_value_ok(mysqli $conn, string $value, string $role, string $current = ''): bool
{
    if ($value === '') return false;
    if ($current !== '' && $value === $current) return true;
    $codes = array_column(array_merge([], ...array_values(programs_by_department($conn))), 'code');
    $departments = programs_departments($conn);
    if ($role === 'student') return in_array($value, $codes, true);
    if ($role === 'employee') return in_array($value, $departments, true);
    return in_array($value, $codes, true) || in_array($value, $departments, true);
}

/**
 * <option>s for the Department / Course dropdown, grouped by department. Programs are marked data-role="student"
 * and departments data-role="employee", so a page can show only the ones for the chosen account type.
 * $roles: which to include. A saved value that's no longer listed is kept as "(current)" so saving doesn't lose it.
 */
function program_options(mysqli $conn, string $selected, array $roles = ['student', 'employee']): string
{
    $html = '<option value="" disabled' . ($selected === '' ? ' selected' : '') . '>Choose…</option>';
    $listed = false;
    if (in_array('student', $roles, true)) {
        foreach (programs_by_department($conn) as $department => $programs) {
            $html .= '<optgroup label="' . e($department) . '" data-role="student">';
            foreach ($programs as $program) {
                $isSelected = $program['code'] === $selected;
                $listed = $listed || $isSelected;
                $html .= '<option value="' . e($program['code']) . '" data-role="student"' . ($isSelected ? ' selected' : '') . '>' . e($program['name']) . '</option>';
            }
            $html .= '</optgroup>';
        }
    }
    if (in_array('employee', $roles, true)) {
        $html .= '<optgroup label="' . (count($roles) > 1 ? 'Department (employees)' : 'Department') . '" data-role="employee">';
        foreach (programs_departments($conn) as $department) {
            $isSelected = $department === $selected;
            $listed = $listed || $isSelected;
            $html .= '<option value="' . e($department) . '" data-role="employee"' . ($isSelected ? ' selected' : '') . '>' . e($department) . '</option>';
        }
        $html .= '</optgroup>';
    }
    if ($selected !== '' && !$listed) {
        $html .= '<optgroup label="Saved before the list"><option value="' . e($selected) . '" selected>' . e($selected) . ' (current)</option></optgroup>';
    }
    return $html;
}
