<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BookingValidationIntegrationTest extends TestCase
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
    public function testBookingValidationCapacityAndDuplicatePrevention(): void
    {
        $identity = self::$db->query('SELECT DATABASE(), CURRENT_USER()')->fetch_row();
        self::assertSame('hostel_test', $identity[0] ?? null, 'Refusing test writes unless the selected database is hostel_test.');
        self::assertSame('hostel_test_user@127.0.0.1', $identity[1] ?? null, 'Refusing test writes unless using the restricted test account.');

        $runId = bin2hex(random_bytes(16));
        $this->fixtureRooms = [];
        $cleanupCompleted = false;
        qa_register_fixture_shutdown_cleanup($runId, $this->fixtureRooms, $cleanupCompleted);
        $students = [];
        $rooms = [];
        $courseId = null;
        $courseName = 'QA integration ' . $runId;

        try {
            $students[] = $this->createStudent($runId, 'valid');
            $students[] = $this->createStudent($runId, 'full');
            $students[] = $this->createStudent($runId, 'invalid');

            $rooms[] = $this->createRoom(2);
            $rooms[] = $this->createRoom(1);
            $rooms[] = $this->createRoom(1);
            $courseId = $this->createCourse($courseName);

            $valid = hostel_create_booking(self::$db, $students[0]['id'], $this->validInput($rooms[0]['room_no'], $courseName));
            self::assertTrue($valid['success'], 'A valid synthetic booking should be accepted.');
            $validBookingId = $this->findBookingId($students[0]);
            self::assertNotNull($validBookingId, 'The valid booking should persist.');
            $availability = hostel_room_availability(self::$db, $rooms[0]['room_no']);
            self::assertSame(['capacity' => 2, 'occupied' => 1, 'available' => 1], $availability);

            $duplicate = hostel_create_booking(self::$db, $students[0]['id'], $this->validInput($rooms[0]['room_no'], $courseName));
            self::assertFalse($duplicate['success'], 'A second active booking for the same synthetic student should be rejected.');
            self::assertSame('You already have an active room booking.', $duplicate['message']);
            self::assertSame(1, $this->activeBookingCount($students[0]));

            $fullRoomBooking = hostel_create_booking(self::$db, $students[1]['id'], $this->validInput($rooms[1]['room_no'], $courseName));
            self::assertTrue($fullRoomBooking['success'], 'The first booking should fill the one-seat synthetic room.');
            self::assertNotNull($this->findBookingId($students[1]), 'The full-room fixture booking should persist.');

            $fullRoomAttempt = hostel_create_booking(self::$db, $students[2]['id'], $this->validInput($rooms[1]['room_no'], $courseName));
            self::assertFalse($fullRoomAttempt['success'], 'A booking into a full room should be rejected.');
            self::assertSame('This room is full. Please choose a room with available seats.', $fullRoomAttempt['message']);
            self::assertSame(1, $this->activeBookingCount($students[1]));
            self::assertSame(0, $this->activeBookingCount($students[2]));

            $invalidInput = $this->validInput($rooms[2]['room_no'], $courseName);
            $invalidInput['stayf'] = '2026-02-30';
            $invalid = hostel_create_booking(self::$db, $students[2]['id'], $invalidInput);
            self::assertFalse($invalid['success'], 'An impossible calendar date should be rejected.');
            self::assertSame('Please choose a valid stay date.', $invalid['message']);
            self::assertSame(0, $this->activeBookingCount($students[2]));
        } finally {
            $cleanupIdentityError = qa_cleanup_identity_error(self::$db);
            if ($cleanupIdentityError !== null) {
                throw new RuntimeException($cleanupIdentityError);
            }

            foreach ($students as $student) {
                $deleteBookings = self::$db->prepare('DELETE FROM registration WHERE user_id = ? AND regno = ?');
                $deleteBookings->bind_param('is', $student['id'], $student['reg_no']);
                $deleteBookings->execute();
                $deleteBookings->close();
            }

            foreach ($students as $student) {
                $deleteStudent = self::$db->prepare('DELETE FROM userregistration WHERE id = ? AND regNo = ? AND email = ?');
                $deleteStudent->bind_param('iss', $student['id'], $student['reg_no'], $student['email']);
                $deleteStudent->execute();
                $deleteStudent->close();
            }

            foreach ($rooms as $room) {
                $deleteRoom = self::$db->prepare('DELETE FROM rooms WHERE id = ? AND room_no = ?');
                $deleteRoom->bind_param('ii', $room['id'], $room['room_no']);
                $deleteRoom->execute();
                $deleteRoom->close();
            }

            if ($courseId !== null) {
                $deleteCourse = self::$db->prepare('DELETE FROM courses WHERE id = ? AND course_fn = ?');
                $deleteCourse->bind_param('is', $courseId, $courseName);
                $deleteCourse->execute();
                $deleteCourse->close();
            }

            $cleanupError = qa_cleanup_run(self::$db, $runId, $this->fixtureRooms);
            if ($cleanupError !== null) {
                throw new RuntimeException($cleanupError);
            }
            $cleanupCompleted = true;
        }
    }

    private function createStudent(string $runId, string $role): array
    {
        $regNo = 'QAINT-' . $runId . '-' . $role;
        $email = 'qa-' . $runId . '-' . $role . '@example.invalid';
        $firstName = 'Synthetic';
        $lastName = ucfirst($role);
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

    private function createRoom(int $capacity): array
    {
        do {
            $roomNo = random_int(1500000000, 2000000000);
            $check = self::$db->prepare('SELECT id FROM rooms WHERE room_no = ? LIMIT 1');
            $check->bind_param('i', $roomNo);
            $check->execute();
            $exists = $check->get_result()->fetch_assoc() !== null;
            $check->close();
        } while ($exists);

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

    private function createCourse(string $courseName): int
    {
        $stmt = self::$db->prepare('INSERT INTO courses (course_fn) VALUES (?)');
        $stmt->bind_param('s', $courseName);
        $stmt->execute();
        $id = self::$db->insert_id;
        $stmt->close();

        return $id;
    }

    private function validInput(int $roomNo, string $courseName): array
    {
        return [
            'room' => $roomNo,
            'stayf' => date('Y-m-d', strtotime('+7 days')),
            'duration' => 1,
            'course' => $courseName,
            'foodstatus' => 0,
        ];
    }

    private function findBookingId(array $student): ?int
    {
        $stmt = self::$db->prepare('SELECT id FROM registration WHERE user_id = ? AND regno = ? AND booking_status = ? LIMIT 1');
        $status = 'active';
        $stmt->bind_param('iss', $student['id'], $student['reg_no'], $status);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (int)$row['id'];
    }

    private function activeBookingCount(array $student): int
    {
        $stmt = self::$db->prepare('SELECT COUNT(*) FROM registration WHERE user_id = ? AND regno = ? AND booking_status = ?');
        $status = 'active';
        $stmt->bind_param('iss', $student['id'], $student['reg_no'], $status);
        $stmt->execute();
        $stmt->bind_result($count);
        $stmt->fetch();
        $stmt->close();

        return (int)$count;
    }
}
