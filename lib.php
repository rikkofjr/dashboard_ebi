<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Mengambil seluruh ID bawahan secara rekursif agar seragam dengan local_atasan_monitoring,
 * sambil tetap menyediakan fallback ke konfigurasi local_dashboard_ebi bila diperlukan.
 *
 * @param string|null $identifier Nilai identifier atasan (username / email / idnumber)
 * @param int $current_depth Kedalaman rekursi saat ini (mulai dari 1)
 * @param bool $reset Paksa reset state static (berguna jika memanggil ulang untuk user lain)
 * @return array Daftar ID user bawahan (integer)
 */
function local_dashboard_ebi_get_semua_bawahan_ids($identifier = null, $current_depth = 1, $reset = false) {
    global $DB, $USER;

    static $all_ids = [];
    static $visited = [];

    if ($reset || ($identifier === null && $current_depth === 1)) {
        $all_ids = [];
        $visited = [];
    }

    // 1. Shortname profile field atasan (utamakan local_atasan_monitoring, fallback ke local_dashboard_ebi).
    $field_shortname = trim((string) get_config('local_atasan_monitoring', 'profile_field_shortname'));
    if ($field_shortname === '') {
        $field_shortname = trim((string) get_config('local_dashboard_ebi', 'field_atasan_langsung'));
    }
    if ($field_shortname === '') {
        $field_shortname = 'atasan_langsung';
    }

    // 2. Metode pencocokan identifier (username / email / idnumber).
    $matchby = trim((string) get_config('local_atasan_monitoring', 'matchby'));
    if ($matchby === '') {
        $matchby = trim((string) get_config('local_dashboard_ebi', 'manager_key_type'));
    }
    $allowed_matchby = ['username', 'email', 'idnumber'];
    if (!in_array($matchby, $allowed_matchby, true)) {
        $matchby = 'username';
    }

    // 3. Batas maksimal kedalaman rekursif (seragam dengan local_atasan_monitoring).
    $raw_maxdepth = get_config('local_atasan_monitoring', 'max_depth');
    if ($raw_maxdepth === false || $raw_maxdepth === null || $raw_maxdepth === '') {
        $raw_maxdepth = get_config('local_dashboard_ebi', 'max_depth');
    }
    $max_depth = (int) $raw_maxdepth;

    if ($max_depth > 0 && $current_depth > $max_depth) {
        return $all_ids;
    }

    // 4. Jika pemanggilan awal tanpa identifier, ambil dari user yang sedang login.
    if ($identifier === null) {
        $identifier = isset($USER->$matchby) ? $USER->$matchby : $USER->username;
    }

    $identifier = trim((string) $identifier);
    if ($identifier === '') {
        return $all_ids;
    }

    // Cegah circular reference / infinite loop.
    $visit_key = $matchby . ':' . strtolower($identifier);
    if (isset($visited[$visit_key])) {
        return $all_ids;
    }
    $visited[$visit_key] = true;

    // 5. Cari bawahan langsung yang aktif (bukan deleted & bukan suspended).
    $sql = "SELECT u.id, u.username, u.email, u.idnumber
              FROM {user} u
              JOIN {user_info_data} uid ON uid.userid = u.id
              JOIN {user_info_field} uif ON uif.id = uid.fieldid
             WHERE uif.shortname = :shortname
               AND LOWER(TRIM(uid.data)) = :identifier
               AND u.deleted = 0
               AND u.suspended = 0";

    $bawahan = $DB->get_records_sql($sql, [
        'shortname'  => $field_shortname,
        'identifier' => strtolower($identifier),
    ]);

    foreach ($bawahan as $b) {
        $uid = (int) $b->id;
        if (!in_array($uid, $all_ids, true)) {
            $all_ids[] = $uid;

            $next_identifier = isset($b->$matchby) ? trim((string) $b->$matchby) : '';
            if ($next_identifier !== '') {
                local_dashboard_ebi_get_semua_bawahan_ids($next_identifier, $current_depth + 1, false);
            }
        }
    }

    return $all_ids;
}

/**
 * Helper pendukung untuk view tab tim di local_dashboard_ebi:
 * Mengambil detail user, jabatan, dan nama atasan langsung berdasarkan daftar ID bawahan.
 *
 * @param array $bawahan_ids
 * @return array Di-index berdasarkan userid
 */
function local_dashboard_ebi_get_team_details(array $bawahan_ids) {
    global $DB;

    if (empty($bawahan_ids)) {
        return [];
    }

    $field_jabatan = trim((string) get_config('local_dashboard_ebi', 'field_level_jabatan'));
    if ($field_jabatan === '') {
        $field_jabatan = 'level_jabatan';
    }

    $field_atasan = trim((string) get_config('local_atasan_monitoring', 'profile_field_shortname'));
    if ($field_atasan === '') {
        $field_atasan = trim((string) get_config('local_dashboard_ebi', 'field_atasan_langsung'));
    }
    if ($field_atasan === '') {
        $field_atasan = 'atasan_langsung';
    }

    $matchby = trim((string) get_config('local_atasan_monitoring', 'matchby'));
    if ($matchby === '') {
        $matchby = trim((string) get_config('local_dashboard_ebi', 'manager_key_type'));
    }
    if (!in_array($matchby, ['username', 'email', 'idnumber'], true)) {
        $matchby = 'username';
    }

    list($insql, $params) = $DB->get_in_or_equal($bawahan_ids, SQL_PARAMS_NAMED, 'uid');
    $params['jab_shortname']    = $field_jabatan;
    $params['atasan_shortname'] = $field_atasan;

    $sql = "SELECT u.id, u.username, u.email, u.idnumber, u.firstname, u.lastname,
                   COALESCE(uid_jab.data, 'unassigned') AS user_target_field,
                   uid_mgr.data AS manager_key_val,
                   u_mgr.firstname AS manager_firstname,
                   u_mgr.lastname AS manager_lastname
              FROM {user} u
         LEFT JOIN {user_info_field} uif_jab ON uif_jab.shortname = :jab_shortname
         LEFT JOIN {user_info_data} uid_jab ON uid_jab.userid = u.id AND uid_jab.fieldid = uif_jab.id
         LEFT JOIN {user_info_field} uif_mgr ON uif_mgr.shortname = :atasan_shortname
         LEFT JOIN {user_info_data} uid_mgr ON uid_mgr.userid = u.id AND uid_mgr.fieldid = uif_mgr.id
         LEFT JOIN {user} u_mgr ON LOWER(TRIM(u_mgr.{$matchby})) = LOWER(TRIM(uid_mgr.data)) AND u_mgr.deleted = 0
             WHERE u.id $insql
               AND u.deleted = 0
               AND u.suspended = 0
          ORDER BY u.firstname ASC, u.lastname ASC";

    return $DB->get_records_sql($sql, $params);
}