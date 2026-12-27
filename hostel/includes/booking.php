<?php
/**
 * Creates a booking while locking the student and room rows.
 * Room-row locking serializes concurrent bookings for one room.
 */
function hostel_create_booking(mysqli $db, int $userId, array $input, bool $insideTransaction = false): array
{
    $ownsTransaction = !$insideTransaction;
    try {
        if ($ownsTransaction) {
            $db->begin_transaction();
        }

        $stmt = $db->prepare('SELECT id, regNo, firstName, middleName, lastName, gender, contactNo, email FROM userregistration WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $student = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$student) {
            throw new RuntimeException('Your student account could not be found. Please sign in again.');
        }

        $regNo = trim((string)$student['regNo']);
        if ($regNo === '' || strlen($regNo) > 255) {
            throw new RuntimeException('Your student registration number is missing or invalid.');
        }
        $roomNo = filter_var($input['room'] ?? null, FILTER_VALIDATE_INT);
        if (!$roomNo || $roomNo < 1) {
            throw new RuntimeException('Please select a valid room.');
        }

        $stmt = $db->prepare('SELECT id, seater, fees FROM rooms WHERE room_no = ? FOR UPDATE');
        $stmt->bind_param('i', $roomNo);
        $stmt->execute();
        $room = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$room) {
            throw new RuntimeException('That room no longer exists. Please select another room.');
        }

        $capacity = max(0, (int)$room['seater']);
        $stmt = $db->prepare("SELECT COUNT(*) FROM registration WHERE roomno = ? AND booking_status = 'active'");
        $stmt->bind_param('i', $roomNo);
        $stmt->execute();
        $stmt->bind_result($occupied);
        $stmt->fetch();
        $stmt->close();
        if ($capacity === 0 || $occupied >= $capacity) {
            throw new RuntimeException('This room is full. Please choose a room with available seats.');
        }

        $email = (string)$student['email'];
        $stmt = $db->prepare("SELECT id FROM registration WHERE booking_status = 'active' AND (user_id = ? OR (user_id IS NULL AND (emailid = ? OR regno = ?))) LIMIT 1 FOR UPDATE");
        $stmt->bind_param('iss', $userId, $email, $regNo);
        $stmt->execute();
        $duplicate = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($duplicate) {
            throw new RuntimeException('You already have an active room booking.');
        }

        $stayFrom = trim((string)($input['stayf'] ?? ''));
        $duration = filter_var($input['duration'] ?? null, FILTER_VALIDATE_INT);
        $course = trim((string)($input['course'] ?? ''));
        $food = (int)($input['foodstatus'] ?? 0);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $stayFrom) || !checkdate((int)substr($stayFrom, 5, 2), (int)substr($stayFrom, 8, 2), (int)substr($stayFrom, 0, 4))) {
            throw new RuntimeException('Please choose a valid stay date.');
        }
        if (!$duration || $duration < 1 || $duration > 12 || $course === '' || !in_array($food, [0, 1], true)) {
            throw new RuntimeException('Please complete the duration, course, and food options.');
        }
        $stmt = $db->prepare('SELECT course_fn FROM courses WHERE course_fn = ? LIMIT 1');
        $stmt->bind_param('s', $course);
        $stmt->execute();
        $courseRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$courseRow) {
            throw new RuntimeException('Please select a course from the available course list.');
        }

        $fields = [
            $roomNo, $capacity, (int)$room['fees'], $food, $stayFrom, $duration, $course, $regNo,
            (string)$student['firstName'], (string)$student['middleName'], (string)$student['lastName'],
            (string)$student['gender'], (int)$student['contactNo'], $email,
            (string)($input['econtact'] ?? ''), (string)($input['gname'] ?? ''),
            (string)($input['grelation'] ?? ''), (string)($input['gcontact'] ?? ''),
            (string)($input['address'] ?? ''), (string)($input['city'] ?? ''),
            (string)($input['state'] ?? ''), (int)($input['pincode'] ?? 0),
            (string)($input['paddress'] ?? ''), (string)($input['pcity'] ?? ''),
            (string)($input['pstate'] ?? ''), (int)($input['ppincode'] ?? 0),
            $userId, 'active'
        ];
        $sql = "INSERT INTO registration (roomno,seater,feespm,foodstatus,stayfrom,duration,course,regno,firstName,middleName,lastName,gender,contactno,emailid,egycontactno,guardianName,guardianRelation,guardianContactno,corresAddress,corresCIty,corresState,corresPincode,pmntAddress,pmntCity,pmnatetState,pmntPincode,user_id,booking_status) VALUES (" . implode(',', array_fill(0, count($fields), '?')) . ')';
        $stmt = $db->prepare($sql);
        $types = str_repeat('s', count($fields));
        $references = [$types];
        foreach ($fields as $key => &$value) {
            $references[] = &$value;
        }
        call_user_func_array([$stmt, 'bind_param'], $references);
        unset($value);
        $stmt->execute();
        $stmt->close();

        if ($ownsTransaction) {
            $db->commit();
        }
        return ['success' => true, 'message' => 'Room booked successfully.'];
    } catch (Throwable $error) {
        if ($ownsTransaction) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
        }
        if (!($error instanceof RuntimeException)) {
            error_log('Hostel booking failed: ' . $error->getMessage());
        }
        $message = $error instanceof RuntimeException ? $error->getMessage() : 'The booking could not be saved. Please try again or contact the administrator.';
        return ['success' => false, 'message' => $message];
    }
}

function hostel_room_availability(mysqli $db, int $roomNo): ?array
{
    $stmt = $db->prepare('SELECT seater FROM rooms WHERE room_no = ?');
    $stmt->bind_param('i', $roomNo);
    $stmt->execute();
    $room = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$room) {
        return null;
    }
    $stmt = $db->prepare("SELECT COUNT(*) FROM registration WHERE roomno = ? AND booking_status = 'active'");
    $stmt->bind_param('i', $roomNo);
    $stmt->execute();
    $stmt->bind_result($occupied);
    $stmt->fetch();
    $stmt->close();
    $capacity = max(0, (int)$room['seater']);
    $occupied = max(0, (int)$occupied);
    return ['capacity' => $capacity, 'occupied' => $occupied, 'available' => max(0, $capacity - $occupied)];
}
