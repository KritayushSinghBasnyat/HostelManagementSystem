<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class BookingCancellationIntegrationTest extends TestCase
{
    private static mysqli $db;
    private array $fixtureRooms = [];

    public static function setUpBeforeClass(): void
    {
        require 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/config.php';
        require_once 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/booking.php';

        if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
            throw new RuntimeException('Guarded test connection was not initialized.');
        }
        self::$db = $mysqli;
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$db) && self::$db instanceof mysqli) {
            self::$db->close();
        }
    }

    public function testGuardedConnectionIdentityWithoutFixtureWrites(): void
    {
        $identity = self::$db->query('SELECT DATABASE(), CURRENT_USER()')->fetch_row();
        self::assertSame('hostel_test', $identity[0] ?? null);
        self::assertSame('hostel_test_user@127.0.0.1', $identity[1] ?? null);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSyntheticStudentCancelsOwnBookingThroughMyRoomPost(): void
    {
        $identity = self::$db->query('SELECT DATABASE(), CURRENT_USER()')->fetch_row();
        self::assertSame('hostel_test', $identity[0] ?? null, 'Refusing fixture writes unless the selected database is hostel_test.');
        self::assertSame('hostel_test_user@127.0.0.1', $identity[1] ?? null, 'Refusing fixture writes unless using the restricted test account.');
        self::assertSame(PHP_SESSION_NONE, session_status(), 'Refusing to alter an already active PHP session.');

        $runId = bin2hex(random_bytes(16));
        $this->fixtureRooms = [];
        $cleanupCompleted = false;
        qa_register_fixture_shutdown_cleanup($runId, $this->fixtureRooms, $cleanupCompleted);
        $students = [];
        $rooms = [];
        $bookingIds = [];
        $appPath = 'C:/xampp/htdocs/HostelManagementsystem-test/hostel';
        $originalCwd = getcwd();
        $oldRequestMethodExists = array_key_exists('REQUEST_METHOD', $_SERVER);
        $oldRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $oldPost = $_POST;
        $sessionId = 'qa' . bin2hex(random_bytes(16));
        $baseOutputLevel = ob_get_level();

        try {
            $students[] = $this->createStudent($runId, 'cancel-owner');
            $students[] = $this->createStudent($runId, 'other-student');
            $rooms[] = $this->createRoom();
            $rooms[] = $this->createRoom();

            $bookingIds[] = $this->createActiveBooking($students[0], $rooms[0], $runId);
            $bookingIds[] = $this->createActiveBooking($students[1], $rooms[1], $runId);

            self::assertSame(['capacity' => 1, 'occupied' => 1, 'available' => 0], hostel_room_availability(self::$db, $rooms[0]['room_no']));
            self::assertSame(['capacity' => 1, 'occupied' => 1, 'available' => 0], hostel_room_availability(self::$db, $rooms[1]['room_no']));

            $csrf = bin2hex(random_bytes(32));
            session_id($sessionId);
            if (!session_start()) {
                throw new RuntimeException('Could not start the isolated synthetic session.');
            }
            $_SESSION = [
                'id' => $students[0]['id'],
                'role' => 'student',
                'hostel_csrf' => $csrf,
            ];
            if (!session_write_close()) {
                throw new RuntimeException('Could not persist the isolated synthetic session for the page handler.');
            }

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'cancel_booking' => '1',
                'csrf' => $csrf,
            ];

            if (!chdir($appPath)) {
                throw new RuntimeException('Could not set the isolated application include directory.');
            }
            $mysqli = self::$db;
            ob_start();
            require $appPath . '/my-room.php';
            $pageOutput = ob_get_clean();

            self::assertIsString($pageOutput);
            self::assertStringContainsString('Booking cancelled. The room seat is now available.', $pageOutput);

            self::assertSame('cancelled', $this->bookingStatus($bookingIds[0], $students[0]['id']));
            self::assertSame(1, $this->bookingHistoryCount($bookingIds[0], $students[0]['id']));
            self::assertSame(['capacity' => 1, 'occupied' => 0, 'available' => 1], hostel_room_availability(self::$db, $rooms[0]['room_no']));

            self::assertSame('active', $this->bookingStatus($bookingIds[1], $students[1]['id']));
            self::assertSame(['capacity' => 1, 'occupied' => 1, 'available' => 0], hostel_room_availability(self::$db, $rooms[1]['room_no']));
        } finally {
            $cleanupIdentityError = qa_cleanup_identity_error(self::$db);
            if ($cleanupIdentityError !== null) {
                throw new RuntimeException($cleanupIdentityError);
            }

            while (ob_get_level() > $baseOutputLevel) {
                ob_end_clean();
            }

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            } elseif (session_id() !== '') {
                session_start();
                $_SESSION = [];
                session_destroy();
            }
            session_id('');

            $_POST = $oldPost;
            if ($oldRequestMethodExists) {
                $_SERVER['REQUEST_METHOD'] = $oldRequestMethod;
            } else {
                unset($_SERVER['REQUEST_METHOD']);
            }
            if (is_string($originalCwd)) {
                chdir($originalCwd);
            }

            foreach ($bookingIds as $index => $bookingId) {
                if (!isset($students[$index])) {
                    continue;
                }
                $studentId = $students[$index]['id'];
                $delete = self::$db->prepare('DELETE FROM registration WHERE id = ? AND user_id = ? AND regno = ?');
                $delete->bind_param('iis', $bookingId, $studentId, $students[$index]['reg_no']);
                $delete->execute();
                $deleted = $delete->affected_rows;
                $delete->close();
                if ($deleted !== 1) {
                    throw new RuntimeException('Scoped booking fixture cleanup did not remove exactly the captured row.');
                }
            }

            foreach ($students as $student) {
                $delete = self::$db->prepare('DELETE FROM userregistration WHERE id = ? AND regNo = ? AND email = ?');
                $delete->bind_param('iss', $student['id'], $student['reg_no'], $student['email']);
                $delete->execute();
                $deleted = $delete->affected_rows;
                $delete->close();
                if ($deleted !== 1) {
                    throw new RuntimeException('Scoped student fixture cleanup did not remove exactly the captured row.');
                }
            }

            foreach ($rooms as $room) {
                $delete = self::$db->prepare('DELETE FROM rooms WHERE id = ? AND room_no = ?');
                $delete->bind_param('ii', $room['id'], $room['room_no']);
                $delete->execute();
                $deleted = $delete->affected_rows;
                $delete->close();
                if ($deleted !== 1) {
                    throw new RuntimeException('Scoped room fixture cleanup did not remove exactly the captured row.');
                }
            }

            $cleanupError = qa_cleanup_run(self::$db, $runId, $this->fixtureRooms);
            if ($cleanupError !== null) {
                throw new RuntimeException($cleanupError);
            }
            $cleanupCompleted = true;
        }
    }

    private function createStudent(string $runId, string $label): array
    {
        $regNo = 'QACANCEL-' . $runId . '-' . $label;
        $email = 'qa-cancel-' . $runId . '-' . $label . '@example.invalid';
        $firstName = 'Synthetic';
        $lastName = ucfirst($label);
        $gender = 'Other';
        $contact = 9000000000;
        $passwordHash = password_hash('synthetic-only-' . $runId, PASSWORD_DEFAULT);

        $stmt = self::$db->prepare('INSERT INTO userregistration (regNo,firstName,lastName,gender,contactNo,email,password) VALUES (?,?,?,?,?,?,?)');
        $stmt->bind_param('ssssiss', $regNo, $firstName, $lastName, $gender, $contact, $email, $passwordHash);
        $stmt->execute();
        $id = self::$db->insert_id;
        $stmt->close();

        return ['id' => $id, 'reg_no' => $regNo, 'email' => $email];
    }

    private function createRoom(): array
    {
        do {
            $roomNo = random_int(1500000000, 2000000000);
            $check = self::$db->prepare('SELECT id FROM rooms WHERE room_no = ? LIMIT 1');
            $check->bind_param('i', $roomNo);
            $check->execute();
            $exists = $check->get_result()->fetch_assoc() !== null;
            $check->close();
        } while ($exists);

        $capacity = 1;
        $fees = 1;
        $stmt = self::$db->prepare('INSERT INTO rooms (seater,room_no,fees) VALUES (?,?,?)');
        $stmt->bind_param('iii', $capacity, $roomNo, $fees);
        $stmt->execute();
        $id = (int)self::$db->insert_id;
        if ($id > 0) {
            $this->fixtureRooms[] = ['id' => $id, 'room_no' => $roomNo];
        }
        $stmt->close();

        return ['id' => $id, 'room_no' => $roomNo];
    }

    private function createActiveBooking(array $student, array $room, string $runId): int
    {
        $course = 'QA cancellation fixture ' . $runId;
        $fields = [
            $room['room_no'], 1, 1, 0, date('Y-m-d', strtotime('+7 days')), 1, $course,
            $student['reg_no'], 'Synthetic', '', 'Student', 'Other', '9000000000',
            $student['email'], $student['id'], 'active',
        ];
        $stmt = self::$db->prepare('INSERT INTO registration (roomno,seater,feespm,foodstatus,stayfrom,duration,course,regno,firstName,middleName,lastName,gender,contactno,emailid,user_id,booking_status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $types = str_repeat('s', count($fields));
        $references = [$types];
        foreach ($fields as $index => &$value) {
            $references[] = &$value;
        }
        call_user_func_array([$stmt, 'bind_param'], $references);
        unset($value);
        $stmt->execute();
        $id = self::$db->insert_id;
        $stmt->close();

        return $id;
    }

    private function bookingStatus(int $bookingId, int $studentId): ?string
    {
        $stmt = self::$db->prepare('SELECT booking_status FROM registration WHERE id = ? AND user_id = ?');
        $stmt->bind_param('ii', $bookingId, $studentId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (string)$row['booking_status'];
    }

    private function bookingHistoryCount(int $bookingId, int $studentId): int
    {
        $stmt = self::$db->prepare('SELECT COUNT(*) FROM registration WHERE id = ? AND user_id = ?');
        $stmt->bind_param('ii', $bookingId, $studentId);
        $stmt->execute();
        $stmt->bind_result($count);
        $stmt->fetch();
        $stmt->close();

        return (int)$count;
    }
}
