<?php

namespace TPT\Core;

/**
 * Support Agent Schedule Manager
 * Handles agent scheduling, availability management, and shift planning
 */
class SupportAgentScheduleManager
{
    private $db;
    private $logger;

    // Schedule types
    const SCHEDULE_TYPE_FIXED = 'fixed';
    const SCHEDULE_TYPE_FLEXIBLE = 'flexible';
    const SCHEDULE_TYPE_ROTATING = 'rotating';
    const SCHEDULE_TYPE_ON_CALL = 'on_call';

    // Shift types
    const SHIFT_TYPE_MORNING = 'morning';
    const SHIFT_TYPE_AFTERNOON = 'afternoon';
    const SHIFT_TYPE_EVENING = 'evening';
    const SHIFT_TYPE_NIGHT = 'night';
    const SHIFT_TYPE_WEEKEND = 'weekend';
    const SHIFT_TYPE_HOLIDAY = 'holiday';

    // Availability status
    const STATUS_AVAILABLE = 'available';
    const STATUS_BUSY = 'busy';
    const STATUS_AWAY = 'away';
    const STATUS_OFFLINE = 'offline';
    const STATUS_BREAK = 'break';
    const STATUS_MEETING = 'meeting';
    const STATUS_TRAINING = 'training';

    // Time zone handling
    const DEFAULT_TIMEZONE = 'UTC';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Create agent schedule
     *
     * @param array $scheduleData Schedule data
     * @return array Result of creation
     */
    public function createAgentSchedule($scheduleData)
    {
        try {
            // Validate schedule data
            $validationRules = [
                'agent_id' => 'required|uuid',
                'schedule_type' => 'required|in:fixed,flexible,rotating,on_call',
                'start_date' => 'required|date',
                'end_date' => 'required|date',
                'timezone' => 'string',
                'shifts' => 'array'
            ];

            $validator = new Validator();
            $validation = $validator->validate($scheduleData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Create schedule
            $stmt = $this->db->prepare("
                INSERT INTO support_agent_schedules (
                    agent_id, schedule_type, start_date, end_date, timezone,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $scheduleData['agent_id'],
                $scheduleData['schedule_type'],
                $scheduleData['start_date'],
                $scheduleData['end_date'],
                $scheduleData['timezone'] ?? self::DEFAULT_TIMEZONE
            ]);

            $scheduleId = $stmt->fetchColumn();

            // Add shifts if provided
            if (!empty($scheduleData['shifts'])) {
                foreach ($scheduleData['shifts'] as $shift) {
                    $this->addScheduleShift($scheduleId, $shift);
                }
            }

            $this->db->commit();

            // Log schedule creation
            $this->logger && $this->logger->info('Agent schedule created', [
                'schedule_id' => $scheduleId,
                'agent_id' => $scheduleData['agent_id'],
                'schedule_type' => $scheduleData['schedule_type']
            ]);

            return [
                'success' => true,
                'message' => 'Agent schedule created successfully',
                'schedule_id' => $scheduleId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Schedule creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create agent schedule: ' . $e->getMessage()];
        }
    }

    /**
     * Update agent availability status
     *
     * @param int $agentId Agent ID
     * @param string $status Availability status
     * @param array $metadata Additional metadata
     * @return array Result of update
     */
    public function updateAgentAvailability($agentId, $status, $metadata = [])
    {
        try {
            // Validate status
            $validStatuses = [
                self::STATUS_AVAILABLE,
                self::STATUS_BUSY,
                self::STATUS_AWAY,
                self::STATUS_OFFLINE,
                self::STATUS_BREAK,
                self::STATUS_MEETING,
                self::STATUS_TRAINING
            ];

            if (!in_array($status, $validStatuses)) {
                return ['success' => false, 'message' => 'Invalid availability status'];
            }

            $this->db->beginTransaction();

            // Update or insert availability status
            $stmt = $this->db->prepare("
                INSERT INTO support_agent_availability (
                    agent_id, status, metadata, last_updated
                ) VALUES (?, ?, ?, NOW())
                ON CONFLICT (agent_id) DO UPDATE SET
                    status = EXCLUDED.status,
                    metadata = EXCLUDED.metadata,
                    last_updated = NOW()
            ");

            $stmt->execute([$agentId, $status, json_encode($metadata)]);

            // Log status change if it's a significant change
            if (in_array($status, [self::STATUS_AWAY, self::STATUS_OFFLINE])) {
                $this->logger && $this->logger->info('Agent availability changed', [
                    'agent_id' => $agentId,
                    'status' => $status,
                    'metadata' => $metadata
                ]);
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Agent availability updated successfully'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Availability update failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to update agent availability'];
        }
    }

    /**
     * Get agent schedule for a specific date range
     *
     * @param int $agentId Agent ID
     * @param string $startDate Start date
     * @param string $endDate End date
     * @return array Agent schedule
     */
    public function getAgentSchedule($agentId, $startDate, $endDate)
    {
        try {
            // Get schedule
            $stmt = $this->db->prepare("
                SELECT * FROM support_agent_schedules
                WHERE agent_id = ? AND start_date <= ? AND end_date >= ?
                ORDER BY start_date DESC
                LIMIT 1
            ");

            $stmt->execute([$agentId, $endDate, $startDate]);
            $schedule = $stmt->fetch();

            if (!$schedule) {
                return [
                    'success' => true,
                    'schedule' => null,
                    'shifts' => []
                ];
            }

            // Get shifts for the schedule
            $shifts = $this->getScheduleShifts($schedule['id'], $startDate, $endDate);

            return [
                'success' => true,
                'schedule' => $schedule,
                'shifts' => $shifts
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get agent schedule failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get agent schedule'];
        }
    }

    /**
     * Get current availability for all agents
     *
     * @return array Agent availability data
     */
    public function getCurrentAgentAvailability()
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    u.id,
                    u.name,
                    u.email,
                    COALESCE(saa.status, 'offline') as status,
                    saa.last_updated,
                    saa.metadata
                FROM users u
                LEFT JOIN support_agent_availability saa ON u.id = saa.agent_id
                WHERE u.id IN (
                    SELECT ur.user_id FROM user_roles ur
                    JOIN roles r ON ur.role_id = r.id
                    WHERE r.name LIKE 'support_%'
                )
                ORDER BY u.name
            ");

            $stmt->execute();
            $agents = $stmt->fetchAll();

            // Decode metadata and calculate time since last update
            foreach ($agents as &$agent) {
                $agent['metadata'] = json_decode($agent['metadata'] ?? '{}', true);
                $agent['time_since_update'] = $agent['last_updated'] ?
                    time() - strtotime($agent['last_updated']) : null;
                $agent['is_online'] = $this->isAgentOnline($agent);
            }

            return [
                'success' => true,
                'agents' => $agents,
                'total_agents' => count($agents),
                'online_agents' => count(array_filter($agents, fn($a) => $a['is_online']))
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get current availability failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get current agent availability'];
        }
    }

    /**
     * Create shift schedule
     *
     * @param array $shiftData Shift data
     * @return array Result of creation
     */
    public function createShift($shiftData)
    {
        try {
            $validationRules = [
                'schedule_id' => 'required|numeric',
                'shift_type' => 'required|in:morning,afternoon,evening,night,weekend,holiday',
                'start_time' => 'required',
                'end_time' => 'required',
                'day_of_week' => 'numeric|min:0|max:6',
                'is_recurring' => 'boolean',
                'capacity' => 'numeric|min:1'
            ];

            $validator = new Validator();
            $validation = $validator->validate($shiftData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $stmt = $this->db->prepare("
                INSERT INTO support_schedule_shifts (
                    schedule_id, shift_type, start_time, end_time,
                    day_of_week, is_recurring, capacity, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                RETURNING id
            ");

            $stmt->execute([
                $shiftData['schedule_id'],
                $shiftData['shift_type'],
                $shiftData['start_time'],
                $shiftData['end_time'],
                $shiftData['day_of_week'] ?? null,
                $shiftData['is_recurring'] ?? true,
                $shiftData['capacity'] ?? 1
            ]);

            $shiftId = $stmt->fetchColumn();

            return [
                'success' => true,
                'message' => 'Shift created successfully',
                'shift_id' => $shiftId
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Shift creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create shift'];
        }
    }

    /**
     * Assign agent to shift
     *
     * @param int $shiftId Shift ID
     * @param int $agentId Agent ID
     * @param string $date Date of assignment
     * @return array Result of assignment
     */
    public function assignAgentToShift($shiftId, $agentId, $date)
    {
        try {
            // Check if shift exists and has capacity
            $stmt = $this->db->prepare("
                SELECT s.*, COUNT(ssa.id) as current_assignments
                FROM support_schedule_shifts s
                LEFT JOIN support_shift_assignments ssa ON s.id = ssa.shift_id
                    AND ssa.assignment_date = ?
                WHERE s.id = ?
                GROUP BY s.id
            ");

            $stmt->execute([$date, $shiftId]);
            $shift = $stmt->fetch();

            if (!$shift) {
                return ['success' => false, 'message' => 'Shift not found'];
            }

            if ($shift['current_assignments'] >= $shift['capacity']) {
                return ['success' => false, 'message' => 'Shift is at full capacity'];
            }

            // Check if agent is already assigned to this shift on this date
            $stmt = $this->db->prepare("
                SELECT id FROM support_shift_assignments
                WHERE shift_id = ? AND agent_id = ? AND assignment_date = ?
            ");

            $stmt->execute([$shiftId, $agentId, $date]);
            if ($stmt->fetch()) {
                return ['success' => false, 'message' => 'Agent is already assigned to this shift'];
            }

            // Create assignment
            $stmt = $this->db->prepare("
                INSERT INTO support_shift_assignments (
                    shift_id, agent_id, assignment_date, created_at
                ) VALUES (?, ?, ?, NOW())
            ");

            $stmt->execute([$shiftId, $agentId, $date]);

            return [
                'success' => true,
                'message' => 'Agent assigned to shift successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Shift assignment failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to assign agent to shift'];
        }
    }

    /**
     * Get agents available for assignment
     *
     * @param string $date Date to check
     * @param string $shiftType Shift type
     * @return array Available agents
     */
    public function getAvailableAgentsForShift($date, $shiftType)
    {
        try {
            // Get agents who are not already assigned to a shift on this date
            $stmt = $this->db->prepare("
                SELECT
                    u.id,
                    u.name,
                    u.email,
                    COALESCE(saa.status, 'offline') as current_status
                FROM users u
                LEFT JOIN support_agent_availability saa ON u.id = saa.agent_id
                WHERE u.id IN (
                    SELECT ur.user_id FROM user_roles ur
                    JOIN roles r ON ur.role_id = r.id
                    WHERE r.name LIKE 'support_%'
                )
                AND u.id NOT IN (
                    SELECT ssa.agent_id
                    FROM support_shift_assignments ssa
                    JOIN support_schedule_shifts sss ON ssa.shift_id = sss.id
                    WHERE ssa.assignment_date = ? AND sss.shift_type = ?
                )
                ORDER BY u.name
            ");

            $stmt->execute([$date, $shiftType]);
            $agents = $stmt->fetchAll();

            // Filter by availability and schedule
            $availableAgents = [];
            foreach ($agents as $agent) {
                if ($this->isAgentAvailableForShift($agent, $date, $shiftType)) {
                    $availableAgents[] = $agent;
                }
            }

            return [
                'success' => true,
                'agents' => $availableAgents,
                'total_available' => count($availableAgents)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get available agents failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get available agents'];
        }
    }

    /**
     * Get shift coverage report
     *
     * @param string $startDate Start date
     * @param string $endDate End date
     * @return array Coverage report
     */
    public function getShiftCoverageReport($startDate, $endDate)
    {
        try {
            $report = [
                'period' => ['from' => $startDate, 'to' => $endDate],
                'daily_coverage' => [],
                'shift_type_coverage' => [],
                'understaffed_shifts' => [],
                'overstaffed_shifts' => []
            ];

            // Get coverage by day and shift type
            $stmt = $this->db->prepare("
                SELECT
                    ssa.assignment_date,
                    sss.shift_type,
                    COUNT(ssa.id) as assigned_agents,
                    sss.capacity,
                    sss.start_time,
                    sss.end_time
                FROM support_schedule_shifts sss
                LEFT JOIN support_shift_assignments ssa ON sss.id = ssa.shift_id
                    AND ssa.assignment_date BETWEEN ? AND ?
                WHERE sss.is_recurring = true
                GROUP BY ssa.assignment_date, sss.id, sss.shift_type, sss.capacity, sss.start_time, sss.end_time
                ORDER BY ssa.assignment_date, sss.start_time
            ");

            $stmt->execute([$startDate, $endDate]);
            $coverageData = $stmt->fetchAll();

            // Process coverage data
            foreach ($coverageData as $coverage) {
                $date = $coverage['assignment_date'];
                $shiftType = $coverage['shift_type'];
                $assigned = (int)$coverage['assigned_agents'];
                $capacity = (int)$coverage['capacity'];

                // Daily coverage
                if (!isset($report['daily_coverage'][$date])) {
                    $report['daily_coverage'][$date] = [
                        'date' => $date,
                        'total_assigned' => 0,
                        'total_capacity' => 0,
                        'shifts' => []
                    ];
                }

                $report['daily_coverage'][$date]['total_assigned'] += $assigned;
                $report['daily_coverage'][$date]['total_capacity'] += $capacity;
                $report['daily_coverage'][$date]['shifts'][] = [
                    'shift_type' => $shiftType,
                    'assigned' => $assigned,
                    'capacity' => $capacity,
                    'coverage_percentage' => $capacity > 0 ? round(($assigned / $capacity) * 100, 2) : 0
                ];

                // Shift type coverage
                if (!isset($report['shift_type_coverage'][$shiftType])) {
                    $report['shift_type_coverage'][$shiftType] = [
                        'shift_type' => $shiftType,
                        'total_assigned' => 0,
                        'total_capacity' => 0,
                        'days_covered' => 0
                    ];
                }

                $report['shift_type_coverage'][$shiftType]['total_assigned'] += $assigned;
                $report['shift_type_coverage'][$shiftType]['total_capacity'] += $capacity;
                $report['shift_type_coverage'][$shiftType]['days_covered']++;

                // Check for under/over staffing
                if ($assigned < $capacity) {
                    $report['understaffed_shifts'][] = [
                        'date' => $date,
                        'shift_type' => $shiftType,
                        'assigned' => $assigned,
                        'capacity' => $capacity,
                        'shortfall' => $capacity - $assigned
                    ];
                } elseif ($assigned > $capacity) {
                    $report['overstaffed_shifts'][] = [
                        'date' => $date,
                        'shift_type' => $shiftType,
                        'assigned' => $assigned,
                        'capacity' => $capacity,
                        'surplus' => $assigned - $capacity
                    ];
                }
            }

            return [
                'success' => true,
                'report' => $report
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Shift coverage report failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to generate shift coverage report'];
        }
    }

    /**
     * Schedule time off for agent
     *
     * @param int $agentId Agent ID
     * @param string $startDate Start date
     * @param string $endDate End date
     * @param string $reason Reason for time off
     * @param string $type Type of time off
     * @return array Result of scheduling
     */
    public function scheduleTimeOff($agentId, $startDate, $endDate, $reason, $type = 'vacation')
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO support_agent_time_off (
                    agent_id, start_date, end_date, reason, type, status, created_at
                ) VALUES (?, ?, ?, ?, ?, 'pending', NOW())
                RETURNING id
            ");

            $stmt->execute([$agentId, $startDate, $endDate, $reason, $type]);

            $timeOffId = $stmt->fetchColumn();

            // Log time off request
            $this->logger && $this->logger->info('Time off scheduled', [
                'agent_id' => $agentId,
                'time_off_id' => $timeOffId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'type' => $type
            ]);

            return [
                'success' => true,
                'message' => 'Time off scheduled successfully',
                'time_off_id' => $timeOffId
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Schedule time off failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to schedule time off'];
        }
    }

    /**
     * Get agent time off requests
     *
     * @param int $agentId Agent ID (optional, null for all)
     * @param string $status Status filter
     * @return array Time off requests
     */
    public function getTimeOffRequests($agentId = null, $status = null)
    {
        try {
            $whereConditions = [];
            $params = [];

            if ($agentId) {
                $whereConditions[] = "sato.agent_id = ?";
                $params[] = $agentId;
            }

            if ($status) {
                $whereConditions[] = "sato.status = ?";
                $params[] = $status;
            }

            $whereClause = !empty($whereConditions) ? "WHERE " . implode(" AND ", $whereConditions) : "";

            $stmt = $this->db->prepare("
                SELECT
                    sato.*,
                    u.name as agent_name,
                    u.email as agent_email
                FROM support_agent_time_off sato
                JOIN users u ON sato.agent_id = u.id
                {$whereClause}
                ORDER BY sato.start_date, sato.created_at
            ");

            $stmt->execute($params);
            $requests = $stmt->fetchAll();

            return [
                'success' => true,
                'requests' => $requests,
                'total_requests' => count($requests)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get time off requests failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get time off requests'];
        }
    }

    /**
     * Approve or reject time off request
     *
     * @param int $timeOffId Time off request ID
     * @param string $action Action (approve/reject)
     * @param int $approvedBy User ID of approver
     * @param string $comments Optional comments
     * @return array Result of action
     */
    public function processTimeOffRequest($timeOffId, $action, $approvedBy, $comments = null)
    {
        try {
            $validActions = ['approve', 'reject'];
            if (!in_array($action, $validActions)) {
                return ['success' => false, 'message' => 'Invalid action'];
            }

            $status = $action === 'approve' ? 'approved' : 'rejected';

            $stmt = $this->db->prepare("
                UPDATE support_agent_time_off
                SET status = ?, approved_by = ?, approved_at = NOW(), comments = ?
                WHERE id = ?
            ");

            $stmt->execute([$status, $approvedBy, $comments, $timeOffId]);

            // Log approval/rejection
            $this->logger && $this->logger->info('Time off request processed', [
                'time_off_id' => $timeOffId,
                'action' => $action,
                'approved_by' => $approvedBy
            ]);

            return [
                'success' => true,
                'message' => "Time off request {$action}d successfully"
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Process time off request failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to process time off request'];
        }
    }

    // Private helper methods

    private function addScheduleShift($scheduleId, $shiftData)
    {
        $stmt = $this->db->prepare("
            INSERT INTO support_schedule_shifts (
                schedule_id, shift_type, start_time, end_time,
                day_of_week, is_recurring, capacity, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");

        $stmt->execute([
            $scheduleId,
            $shiftData['shift_type'],
            $shiftData['start_time'],
            $shiftData['end_time'],
            $shiftData['day_of_week'] ?? null,
            $shiftData['is_recurring'] ?? true,
            $shiftData['capacity'] ?? 1
        ]);
    }

    private function getScheduleShifts($scheduleId, $startDate, $endDate)
    {
        $stmt = $this->db->prepare("
            SELECT * FROM support_schedule_shifts
            WHERE schedule_id = ?
            ORDER BY day_of_week, start_time
        ");

        $stmt->execute([$scheduleId]);
        return $stmt->fetchAll();
    }

    private function isAgentOnline($agent)
    {
        if ($agent['status'] === self::STATUS_OFFLINE) {
            return false;
        }

        // Consider agent offline if no update in last 30 minutes
        if ($agent['time_since_update'] && $agent['time_since_update'] > 1800) {
            return false;
        }

        return true;
    }

    private function isAgentAvailableForShift($agent, $date, $shiftType)
    {
        // Check if agent has time off on this date
        $stmt = $this->db->prepare("
            SELECT id FROM support_agent_time_off
            WHERE agent_id = ? AND status = 'approved'
                AND start_date <= ? AND end_date >= ?
        ");

        $stmt->execute([$agent['id'], $date, $date]);
        if ($stmt->fetch()) {
            return false;
        }

        // Check current availability status
        if ($agent['status'] === self::STATUS_AWAY || $agent['status'] === self::STATUS_OFFLINE) {
            return false;
        }

        // Check if agent is already assigned to another shift on this date
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as assignments FROM support_shift_assignments ssa
            JOIN support_schedule_shifts sss ON ssa.shift_id = sss.id
            WHERE ssa.agent_id = ? AND ssa.assignment_date = ?
                AND sss.shift_type != ?
        ");

        $stmt->execute([$agent['id'], $date, $shiftType]);
        $existingAssignments = $stmt->fetch()['assignments'];

        // Allow multiple assignments but prefer agents with fewer assignments
        return $existingAssignments < 2;
    }

    /**
     * Get supported schedule types
     */
    public function getSupportedScheduleTypes()
    {
        return [
            self::SCHEDULE_TYPE_FIXED => 'Fixed Schedule',
            self::SCHEDULE_TYPE_FLEXIBLE => 'Flexible Schedule',
            self::SCHEDULE_TYPE_ROTATING => 'Rotating Schedule',
            self::SCHEDULE_TYPE_ON_CALL => 'On Call'
        ];
    }

    /**
     * Get supported shift types
     */
    public function getSupportedShiftTypes()
    {
        return [
            self::SHIFT_TYPE_MORNING => 'Morning (9 AM - 5 PM)',
            self::SHIFT_TYPE_AFTERNOON => 'Afternoon (1 PM - 9 PM)',
            self::SHIFT_TYPE_EVENING => 'Evening (5 PM - 1 AM)',
            self::SHIFT_TYPE_NIGHT => 'Night (9 PM - 5 AM)',
            self::SHIFT_TYPE_WEEKEND => 'Weekend',
            self::SHIFT_TYPE_HOLIDAY => 'Holiday'
        ];
    }

    /**
     * Get supported availability statuses
     */
    public function getSupportedAvailabilityStatuses()
    {
        return [
            self::STATUS_AVAILABLE => 'Available',
            self::STATUS_BUSY => 'Busy',
            self::STATUS_AWAY => 'Away',
            self::STATUS_OFFLINE => 'Offline',
            self::STATUS_BREAK => 'On Break',
            self::STATUS_MEETING => 'In Meeting',
            self::STATUS_TRAINING => 'Training'
        ];
    }
}
