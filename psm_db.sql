-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: db:3306
-- Generation Time: Dec 06, 2026 at 08:59 AM
-- Server version: 12.3.3-MariaDB-ubu2404
-- PHP Version: 8.3.33

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `psm_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `alert_device`
--

CREATE TABLE `alert_device` (
  `device_id` int(11) NOT NULL,
  `device_name` varchar(100) NOT NULL,
  `exam_hall_id` int(11) DEFAULT NULL,
  `ip_address` varchar(64) DEFAULT NULL,
  `port` int(11) NOT NULL DEFAULT 80,
  `api_token` varchar(64) NOT NULL,
  `operational_status` varchar(20) NOT NULL DEFAULT 'offline',
  `is_muted` tinyint(1) NOT NULL DEFAULT 0,
  `last_seen` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `attendance_record`
--

CREATE TABLE `attendance_record` (
  `record_id` int(11) NOT NULL,
  `session_id` int(11) NOT NULL,
  `matric_id` varchar(50) NOT NULL,
  `timestamp` datetime DEFAULT NULL,
  `leave_time` datetime DEFAULT NULL,
  `status` varchar(50) NOT NULL,
  `recognition_event` varchar(255) DEFAULT NULL,
  `manual_tick_by_user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `camera`
--

CREATE TABLE `camera` (
  `camera_id` int(11) NOT NULL,
  `exam_hall_id` int(11) DEFAULT NULL,
  `rtsp` varchar(100) NOT NULL,
  `source_type` varchar(20) NOT NULL DEFAULT 'rtsp',
  `operational_status` varchar(50) NOT NULL,
  `last_seen` datetime DEFAULT NULL,
  `type` varchar(30) NOT NULL DEFAULT 'attendance'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `course`
--

CREATE TABLE `course` (
  `course_code` varchar(100) NOT NULL,
  `course_name` varchar(150) NOT NULL,
  `faculty_code` varchar(50) DEFAULT 'FSKTM'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `course_section`
--

CREATE TABLE `course_section` (
  `section_id` int(11) NOT NULL,
  `course_code` varchar(100) NOT NULL,
  `section_code` int(11) NOT NULL,
  `semester_id` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `exam_hall`
--

CREATE TABLE `exam_hall` (
  `exam_hall_id` int(11) NOT NULL,
  `location` varchar(50) NOT NULL,
  `capacity` int(11) NOT NULL DEFAULT 0,
  `layout_rows` int(11) NOT NULL DEFAULT 10,
  `layout_cols` int(11) NOT NULL DEFAULT 15,
  `layout_grid` longtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `exam_seat`
--

CREATE TABLE `exam_seat` (
  `seat_id` int(11) NOT NULL,
  `session_id` int(11) NOT NULL,
  `matric_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `seat_number` varchar(10) NOT NULL,
  `grid_row` int(11) NOT NULL,
  `grid_col` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- --------------------------------------------------------

--
-- Table structure for table `exam_session`
--

CREATE TABLE `exam_session` (
  `session_id` int(11) NOT NULL,
  `sitting_id` int(11) NOT NULL,
  `course_code` varchar(100) NOT NULL,
  `end_time` time NOT NULL,
  `auto_end_time` time DEFAULT NULL,
  `status` varchar(50) NOT NULL DEFAULT 'Scheduled',
  `is_auto_end` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `facial_embedding`
--

CREATE TABLE `facial_embedding` (
  `embedding_id` int(11) NOT NULL,
  `user_id` varchar(50) NOT NULL,
  `face_embedding` vector(512) NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `faculty`
--

CREATE TABLE `faculty` (
  `faculty_code` varchar(50) NOT NULL,
  `faculty_name` varchar(150) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `hall_sitting`
--

CREATE TABLE `hall_sitting` (
  `sitting_id` int(11) NOT NULL,
  `exam_hall_id` int(11) NOT NULL,
  `exam_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `auto_start_time` time DEFAULT NULL,
  `is_auto_start` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `invigilator`
--

CREATE TABLE `invigilator` (
  `invigilator_id` varchar(50) NOT NULL,
  `user_id` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notification`
--

CREATE TABLE `notification` (
  `notification_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `message` varchar(300) NOT NULL,
  `type` varchar(50) NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `recognition_event`
--

CREATE TABLE `recognition_event` (
  `id` int(11) NOT NULL,
  `session_id` int(11) NOT NULL,
  `event_type` varchar(50) NOT NULL,
  `matric_id` varchar(50) DEFAULT NULL,
  `name` varchar(100) DEFAULT NULL,
  `seat` varchar(50) DEFAULT NULL,
  `distance` float DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- --------------------------------------------------------

--
-- Table structure for table `registered_course`
--

CREATE TABLE `registered_course` (
  `registered_course_id` int(11) NOT NULL,
  `matric_id` varchar(50) NOT NULL,
  `course_code` varchar(20) NOT NULL,
  `section_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `report`
--

CREATE TABLE `report` (
  `report_id` int(11) NOT NULL,
  `session_id` int(11) NOT NULL,
  `file_path` varchar(250) NOT NULL,
  `generated_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `semester`
--

CREATE TABLE `semester` (
  `semester_id` int(11) NOT NULL,
  `academic_year` varchar(20) NOT NULL,
  `semester_no` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- --------------------------------------------------------

--
-- Table structure for table `session_invigilator`
--

CREATE TABLE `session_invigilator` (
  `session_invigilator_id` int(11) NOT NULL,
  `invigilator_id` varchar(50) NOT NULL,
  `session_id` int(11) NOT NULL,
  `role` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- --------------------------------------------------------

--
-- Table structure for table `student`
--

CREATE TABLE `student` (
  `matric_id` varchar(50) NOT NULL,
  `has_face` tinyint(1) NOT NULL,
  `faculty_code` varchar(50) NOT NULL,
  `programme` varchar(110) NOT NULL,
  `user_id` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `temporary_leave`
--

CREATE TABLE `temporary_leave` (
  `leave_id` int(11) NOT NULL,
  `session_id` int(11) NOT NULL,
  `matric_id` varchar(50) NOT NULL,
  `leave_time` datetime NOT NULL,
  `return_time` datetime DEFAULT NULL,
  `duration` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `user_id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `email` varchar(50) NOT NULL,
  `password` varchar(250) NOT NULL,
  `role` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `alert_device`
--
ALTER TABLE `alert_device`
  ADD PRIMARY KEY (`device_id`),
  ADD KEY `idx_alert_device_hall` (`exam_hall_id`);

--
-- Indexes for table `attendance_record`
--
ALTER TABLE `attendance_record`
  ADD PRIMARY KEY (`record_id`),
  ADD KEY `session_id` (`session_id`),
  ADD KEY `matric_id` (`matric_id`);

--
-- Indexes for table `camera`
--
ALTER TABLE `camera`
  ADD PRIMARY KEY (`camera_id`),
  ADD KEY `fk_camera_hall` (`exam_hall_id`);

--
-- Indexes for table `course`
--
ALTER TABLE `course`
  ADD PRIMARY KEY (`course_code`),
  ADD KEY `fk_course_faculty` (`faculty_code`);

--
-- Indexes for table `course_section`
--
ALTER TABLE `course_section`
  ADD PRIMARY KEY (`section_id`),
  ADD KEY `course_code` (`course_code`),
  ADD KEY `semester_id` (`semester_id`);

--
-- Indexes for table `exam_hall`
--
ALTER TABLE `exam_hall`
  ADD PRIMARY KEY (`exam_hall_id`);

--
-- Indexes for table `exam_seat`
--
ALTER TABLE `exam_seat`
  ADD PRIMARY KEY (`seat_id`),
  ADD KEY `idx_session_id` (`session_id`),
  ADD KEY `idx_matric_id` (`matric_id`);

--
-- Indexes for table `exam_session`
--
ALTER TABLE `exam_session`
  ADD PRIMARY KEY (`session_id`),
  ADD KEY `program_code` (`course_code`),
  ADD KEY `fk_session_sitting` (`sitting_id`);

--
-- Indexes for table `facial_embedding`
--
ALTER TABLE `facial_embedding`
  ADD PRIMARY KEY (`embedding_id`);

--
-- Indexes for table `faculty`
--
ALTER TABLE `faculty`
  ADD PRIMARY KEY (`faculty_code`);

--
-- Indexes for table `hall_sitting`
--
ALTER TABLE `hall_sitting`
  ADD PRIMARY KEY (`sitting_id`),
  ADD KEY `idx_sitting_hall_date` (`exam_hall_id`,`exam_date`);

--
-- Indexes for table `invigilator`
--
ALTER TABLE `invigilator`
  ADD PRIMARY KEY (`invigilator_id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `notification`
--
ALTER TABLE `notification`
  ADD PRIMARY KEY (`notification_id`);

--
-- Indexes for table `recognition_event`
--
ALTER TABLE `recognition_event`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `registered_course`
--
ALTER TABLE `registered_course`
  ADD PRIMARY KEY (`registered_course_id`),
  ADD KEY `fk_registered_course_section` (`section_id`);

--
-- Indexes for table `report`
--
ALTER TABLE `report`
  ADD PRIMARY KEY (`report_id`);

--
-- Indexes for table `semester`
--
ALTER TABLE `semester`
  ADD PRIMARY KEY (`semester_id`);

--
-- Indexes for table `session_invigilator`
--
ALTER TABLE `session_invigilator`
  ADD PRIMARY KEY (`session_invigilator_id`),
  ADD KEY `invigilator_id` (`invigilator_id`),
  ADD KEY `session_id` (`session_id`);

--
-- Indexes for table `student`
--
ALTER TABLE `student`
  ADD PRIMARY KEY (`matric_id`),
  ADD KEY `fk_student_faculty` (`faculty_code`);

--
-- Indexes for table `temporary_leave`
--
ALTER TABLE `temporary_leave`
  ADD PRIMARY KEY (`leave_id`),
  ADD KEY `session_id` (`session_id`),
  ADD KEY `matric_id` (`matric_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`user_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `alert_device`
--
ALTER TABLE `alert_device`
  MODIFY `device_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `attendance_record`
--
ALTER TABLE `attendance_record`
  MODIFY `record_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `camera`
--
ALTER TABLE `camera`
  MODIFY `camera_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `course_section`
--
ALTER TABLE `course_section`
  MODIFY `section_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `exam_hall`
--
ALTER TABLE `exam_hall`
  MODIFY `exam_hall_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `exam_seat`
--
ALTER TABLE `exam_seat`
  MODIFY `seat_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `exam_session`
--
ALTER TABLE `exam_session`
  MODIFY `session_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `facial_embedding`
--
ALTER TABLE `facial_embedding`
  MODIFY `embedding_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `hall_sitting`
--
ALTER TABLE `hall_sitting`
  MODIFY `sitting_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notification`
--
ALTER TABLE `notification`
  MODIFY `notification_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `recognition_event`
--
ALTER TABLE `recognition_event`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `registered_course`
--
ALTER TABLE `registered_course`
  MODIFY `registered_course_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `report`
--
ALTER TABLE `report`
  MODIFY `report_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `semester`
--
ALTER TABLE `semester`
  MODIFY `semester_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `session_invigilator`
--
ALTER TABLE `session_invigilator`
  MODIFY `session_invigilator_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `temporary_leave`
--
ALTER TABLE `temporary_leave`
  MODIFY `leave_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `user_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `exam_session`
--
ALTER TABLE `exam_session`
  ADD CONSTRAINT `fk_session_sitting` FOREIGN KEY (`sitting_id`) REFERENCES `hall_sitting` (`sitting_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `invigilator`
--
ALTER TABLE `invigilator`
  ADD CONSTRAINT `1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

--
-- Constraints for table `registered_course`
--
ALTER TABLE `registered_course`
  ADD CONSTRAINT `fk_registered_course_section` FOREIGN KEY (`section_id`) REFERENCES `course_section` (`section_id`) ON DELETE SET NULL ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
