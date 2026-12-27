<?php

namespace TPT\Core;

/**
 * File Attachment Manager
 * Handles file uploads, storage, and management for support tickets
 */
class FileAttachmentManager
{
    private $db;
    private $logger;
    private $uploadPath;
    private $maxFileSize;
    private $allowedTypes;
    private $maxFilesPerTicket;

    // File size limits (in bytes)
    const MAX_FILE_SIZE_GENERAL = 10485760; // 10MB
    const MAX_FILE_SIZE_IMAGES = 5242880;  // 5MB
    const MAX_FILE_SIZE_DOCUMENTS = 20971520; // 20MB

    // Maximum files per ticket
    const MAX_FILES_PER_TICKET = 10;

    // Allowed file types
    private $allowedMimeTypes = [
        // Images
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'image/svg+xml' => ['svg'],

        // Documents
        'application/pdf' => ['pdf'],
        'application/msword' => ['doc'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.ms-excel' => ['xls'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
        'application/vnd.ms-powerpoint' => ['ppt'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx'],
        'text/plain' => ['txt'],
        'text/csv' => ['csv'],

        // Archives
        'application/zip' => ['zip'],
        'application/x-rar-compressed' => ['rar'],
        'application/x-7z-compressed' => ['7z'],

        // Other
        'application/json' => ['json'],
        'application/xml' => ['xml'],
        'text/xml' => ['xml']
    ];

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
        $this->uploadPath = dirname(__DIR__, 2) . '/uploads/support_attachments/';
        $this->maxFileSize = self::MAX_FILE_SIZE_GENERAL;
        $this->maxFilesPerTicket = self::MAX_FILES_PER_TICKET;
        $this->allowedTypes = array_keys($this->allowedMimeTypes);

        // Create upload directory if it doesn't exist
        if (!is_dir($this->uploadPath)) {
            mkdir($this->uploadPath, 0755, true);
        }
    }

    /**
     * Upload files for a support ticket
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User uploading the files
     * @param array $files Uploaded files array
     * @return array Upload results
     */
    public function uploadFiles($ticketId, $userId, $files)
    {
        try {
            // Validate ticket exists and user has permission
            if (!$this->validateTicketAccess($ticketId, $userId)) {
                return ['success' => false, 'message' => 'Access denied or ticket not found'];
            }

            // Check current file count for this ticket
            $currentFileCount = $this->getTicketFileCount($ticketId);
            if ($currentFileCount >= $this->maxFilesPerTicket) {
                return [
                    'success' => false,
                    'message' => "Maximum {$this->maxFilesPerTicket} files allowed per ticket"
                ];
            }

            $uploadedFiles = [];
            $errors = [];

            foreach ($files as $file) {
                if ($currentFileCount + count($uploadedFiles) >= $this->maxFilesPerTicket) {
                    $errors[] = 'Maximum file limit reached';
                    break;
                }

                $result = $this->processFileUpload($ticketId, $userId, $file);
                if ($result['success']) {
                    $uploadedFiles[] = $result['file'];
                } else {
                    $errors[] = $result['message'];
                }
            }

            return [
                'success' => !empty($uploadedFiles),
                'uploaded_files' => $uploadedFiles,
                'errors' => $errors,
                'total_uploaded' => count($uploadedFiles)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('File upload failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'File upload failed: ' . $e->getMessage()];
        }
    }

    /**
     * Process individual file upload
     */
    private function processFileUpload($ticketId, $userId, $file)
    {
        try {
            // Validate file
            $validation = $this->validateFile($file);
            if (!$validation['valid']) {
                return ['success' => false, 'message' => $validation['message']];
            }

            // Generate unique filename
            $fileName = $this->generateUniqueFileName($file['name']);
            $filePath = $this->uploadPath . $fileName;

            // Move the file into storage. HTTP uploads must use move_uploaded_file; server-created
            // temp files (decoded from a JSON body) are not uploads, so they are renamed instead.
            $moved = is_uploaded_file($file['tmp_name'])
                ? move_uploaded_file($file['tmp_name'], $filePath)
                : rename($file['tmp_name'], $filePath);
            if (!$moved) {
                return ['success' => false, 'message' => 'Failed to save file'];
            }

            // Get file metadata
            $fileSize = filesize($filePath);
            $mimeType = mime_content_type($filePath);
            $fileHash = hash_file('sha256', $filePath);

            // Save file record to database
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_attachments (
                    ticket_id, uploaded_by, original_filename, stored_filename,
                    file_path, file_size, mime_type, file_hash, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
                RETURNING id
            ");

            $stmt->execute([
                $ticketId,
                $userId,
                $file['name'],
                $fileName,
                $filePath,
                $fileSize,
                $mimeType,
                $fileHash
            ]);

            $attachmentId = $stmt->fetchColumn();

            // Generate thumbnail for images
            $thumbnailPath = null;
            if ($this->isImage($mimeType)) {
                $thumbnailPath = $this->generateThumbnail($filePath, $fileName);
            }

            // Update thumbnail path if generated
            if ($thumbnailPath) {
                $stmt = $this->db->prepare("
                    UPDATE support_ticket_attachments
                    SET thumbnail_path = ?
                    WHERE id = ?
                ");
                $stmt->execute([$thumbnailPath, $attachmentId]);
            }

            // Log upload
            $this->logger && $this->logger->info('File uploaded', [
                'ticket_id' => $ticketId,
                'user_id' => $userId,
                'filename' => $file['name'],
                'file_size' => $fileSize
            ]);

            return [
                'success' => true,
                'file' => [
                    'id' => $attachmentId,
                    'original_filename' => $file['name'],
                    'stored_filename' => $fileName,
                    'file_size' => $fileSize,
                    'mime_type' => $mimeType,
                    'thumbnail_path' => $thumbnailPath
                ]
            ];

        } catch (\Exception $e) {
            // Clean up uploaded file if database insert failed
            if (isset($filePath) && file_exists($filePath)) {
                unlink($filePath);
            }
            throw $e;
        }
    }

    /**
     * Validate uploaded file
     */
    private function validateFile($file)
    {
        // Check for upload errors
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['valid' => false, 'message' => $this->getUploadErrorMessage($file['error'])];
        }

        // Check file size
        if ($file['size'] > $this->maxFileSize) {
            return [
                'valid' => false,
                'message' => 'File size exceeds limit of ' . $this->formatFileSize($this->maxFileSize)
            ];
        }

        // Check MIME type
        $mimeType = mime_content_type($file['tmp_name']);
        if (!in_array($mimeType, $this->allowedTypes)) {
            return ['valid' => false, 'message' => 'File type not allowed'];
        }

        // Check file extension matches MIME type
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!isset($this->allowedMimeTypes[$mimeType]) ||
            !in_array($extension, $this->allowedMimeTypes[$mimeType])) {
            return ['valid' => false, 'message' => 'File extension does not match file type'];
        }

        // Check for malicious content (basic check)
        if ($this->containsMaliciousContent($file['tmp_name'])) {
            return ['valid' => false, 'message' => 'File contains potentially malicious content'];
        }

        return ['valid' => true];
    }

    /**
     * Get upload error message
     */
    private function getUploadErrorMessage($errorCode)
    {
        switch ($errorCode) {
            case UPLOAD_ERR_INI_SIZE:
                return 'File exceeds server upload limit';
            case UPLOAD_ERR_FORM_SIZE:
                return 'File exceeds form upload limit';
            case UPLOAD_ERR_PARTIAL:
                return 'File was only partially uploaded';
            case UPLOAD_ERR_NO_FILE:
                return 'No file was uploaded';
            case UPLOAD_ERR_NO_TMP_DIR:
                return 'Missing temporary folder';
            case UPLOAD_ERR_CANT_WRITE:
                return 'Failed to write file to disk';
            case UPLOAD_ERR_EXTENSION:
                return 'File upload stopped by extension';
            default:
                return 'Unknown upload error';
        }
    }

    /**
     * Generate unique filename
     */
    private function generateUniqueFileName($originalName)
    {
        $extension = pathinfo($originalName, PATHINFO_EXTENSION);
        $basename = pathinfo($originalName, PATHINFO_FILENAME);

        // Sanitize filename
        $basename = preg_replace('/[^a-zA-Z0-9\-_\.]/', '_', $basename);

        do {
            $uniqueId = uniqid('', true);
            $fileName = $uniqueId . '_' . $basename . '.' . $extension;
        } while (file_exists($this->uploadPath . $fileName));

        return $fileName;
    }

    /**
     * Check if file contains malicious content
     */
    private function containsMaliciousContent($filePath)
    {
        $content = file_get_contents($filePath);

        // Check for common malicious patterns
        $maliciousPatterns = [
            '/<\?php/i',
            '/<script/i',
            '/javascript:/i',
            '/vbscript:/i',
            '/onload=/i',
            '/onerror=/i'
        ];

        foreach ($maliciousPatterns as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Generate thumbnail for images
     */
    private function generateThumbnail($filePath, $fileName)
    {
        try {
            $extension = pathinfo($fileName, PATHINFO_EXTENSION);
            $thumbnailName = 'thumb_' . $fileName;
            $thumbnailPath = $this->uploadPath . 'thumbnails/' . $thumbnailName;

            // Create thumbnails directory if it doesn't exist
            $thumbnailDir = dirname($thumbnailPath);
            if (!is_dir($thumbnailDir)) {
                mkdir($thumbnailDir, 0755, true);
            }

            // Generate thumbnail based on image type
            $imageInfo = getimagesize($filePath);
            if (!$imageInfo) {
                return null;
            }

            $width = $imageInfo[0];
            $height = $imageInfo[1];
            $mimeType = $imageInfo['mime'];

            // Calculate thumbnail size (max 200px)
            $maxSize = 200;
            if ($width > $height) {
                $newWidth = $maxSize;
                $newHeight = ($height / $width) * $maxSize;
            } else {
                $newHeight = $maxSize;
                $newWidth = ($width / $height) * $maxSize;
            }

            // Create thumbnail
            $thumbnail = imagecreatetruecolor($newWidth, $newHeight);

            switch ($mimeType) {
                case 'image/jpeg':
                    $source = imagecreatefromjpeg($filePath);
                    break;
                case 'image/png':
                    $source = imagecreatefrompng($filePath);
                    imagealphablending($thumbnail, false);
                    imagesavealpha($thumbnail, true);
                    break;
                case 'image/gif':
                    $source = imagecreatefromgif($filePath);
                    break;
                case 'image/webp':
                    $source = imagecreatefromwebp($filePath);
                    break;
                default:
                    return null;
            }

            if (!$source) {
                return null;
            }

            imagecopyresampled($thumbnail, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

            // Save thumbnail
            switch ($mimeType) {
                case 'image/jpeg':
                    imagejpeg($thumbnail, $thumbnailPath, 85);
                    break;
                case 'image/png':
                    imagepng($thumbnail, $thumbnailPath, 8);
                    break;
                case 'image/gif':
                    imagegif($thumbnail, $thumbnailPath);
                    break;
                case 'image/webp':
                    imagewebp($thumbnail, $thumbnailPath, 85);
                    break;
            }

            imagedestroy($thumbnail);
            imagedestroy($source);

            return $thumbnailPath;

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Thumbnail generation failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Check if MIME type is an image
     */
    private function isImage($mimeType)
    {
        return strpos($mimeType, 'image/') === 0;
    }

    /**
     * Get ticket attachments
     */
    public function getTicketAttachments($ticketId, $userId = null)
    {
        try {
            // Check access if user ID provided
            if ($userId && !$this->validateTicketAccess($ticketId, $userId)) {
                return ['success' => false, 'message' => 'Access denied'];
            }

            $stmt = $this->db->prepare("
                SELECT
                    sta.*,
                    u.name as uploaded_by_name,
                    u.email as uploaded_by_email
                FROM support_ticket_attachments sta
                LEFT JOIN users u ON sta.uploaded_by = u.id
                WHERE sta.ticket_id = ?
                ORDER BY sta.created_at DESC
            ");

            $stmt->execute([$ticketId]);
            $attachments = $stmt->fetchAll();

            // Add download URLs and format file sizes
            foreach ($attachments as &$attachment) {
                $attachment['download_url'] = $this->generateDownloadUrl($attachment['id']);
                $attachment['formatted_size'] = $this->formatFileSize($attachment['file_size']);
                $attachment['is_image'] = $this->isImage($attachment['mime_type']);
            }

            return [
                'success' => true,
                'attachments' => $attachments,
                'total_count' => count($attachments)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get attachments failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get attachments'];
        }
    }

    /**
     * Download attachment
     */
    public function downloadAttachment($attachmentId, $userId = null)
    {
        try {
            // Get attachment details
            $stmt = $this->db->prepare("
                SELECT sta.*, st.user_id as ticket_user_id
                FROM support_ticket_attachments sta
                JOIN support_tickets st ON sta.ticket_id = st.id
                WHERE sta.id = ?
            ");

            $stmt->execute([$attachmentId]);
            $attachment = $stmt->fetch();

            if (!$attachment) {
                return ['success' => false, 'message' => 'Attachment not found'];
            }

            // Check access
            if ($userId && $attachment['ticket_user_id'] != $userId) {
                // Check if user is an agent/admin
                if (!$this->isAgentOrAdmin($userId)) {
                    return ['success' => false, 'message' => 'Access denied'];
                }
            }

            // Check if file exists
            if (!file_exists($attachment['file_path'])) {
                return ['success' => false, 'message' => 'File not found on disk'];
            }

            // Log download
            $this->logger && $this->logger->info('Attachment downloaded', [
                'attachment_id' => $attachmentId,
                'user_id' => $userId,
                'filename' => $attachment['original_filename']
            ]);

            return [
                'success' => true,
                'attachment' => $attachment,
                'file_path' => $attachment['file_path'],
                'filename' => $attachment['original_filename'],
                'mime_type' => $attachment['mime_type']
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Download attachment failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Download failed'];
        }
    }

    /**
     * Delete attachment
     */
    public function deleteAttachment($attachmentId, $userId)
    {
        try {
            // Get attachment details
            $stmt = $this->db->prepare("
                SELECT sta.*, st.user_id as ticket_user_id
                FROM support_ticket_attachments sta
                JOIN support_tickets st ON sta.ticket_id = st.id
                WHERE sta.id = ?
            ");

            $stmt->execute([$attachmentId]);
            $attachment = $stmt->fetch();

            if (!$attachment) {
                return ['success' => false, 'message' => 'Attachment not found'];
            }

            // Check permissions
            if ($attachment['uploaded_by'] != $userId && !$this->isAgentOrAdmin($userId)) {
                return ['success' => false, 'message' => 'Permission denied'];
            }

            // Delete physical files
            if (file_exists($attachment['file_path'])) {
                unlink($attachment['file_path']);
            }

            if ($attachment['thumbnail_path'] && file_exists($attachment['thumbnail_path'])) {
                unlink($attachment['thumbnail_path']);
            }

            // Delete database record
            $stmt = $this->db->prepare("DELETE FROM support_ticket_attachments WHERE id = ?");
            $stmt->execute([$attachmentId]);

            // Log deletion
            $this->logger && $this->logger->info('Attachment deleted', [
                'attachment_id' => $attachmentId,
                'user_id' => $userId,
                'filename' => $attachment['original_filename']
            ]);

            return [
                'success' => true,
                'message' => 'Attachment deleted successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Delete attachment failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Delete failed'];
        }
    }

    /**
     * Get attachment statistics
     */
    public function getAttachmentStats($dateFrom, $dateTo)
    {
        try {
            $stats = [];

            // Total attachments
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as total_attachments
                FROM support_ticket_attachments
                WHERE created_at BETWEEN ? AND ?
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['total_attachments'] = $stmt->fetch()['total_attachments'];

            // Attachments by type
            $stmt = $this->db->prepare("
                SELECT
                    CASE
                        WHEN mime_type LIKE 'image/%' THEN 'image'
                        WHEN mime_type LIKE 'application/%' THEN 'document'
                        WHEN mime_type LIKE 'text/%' THEN 'text'
                        ELSE 'other'
                    END as file_type,
                    COUNT(*) as count,
                    SUM(file_size) as total_size
                FROM support_ticket_attachments
                WHERE created_at BETWEEN ? AND ?
                GROUP BY
                    CASE
                        WHEN mime_type LIKE 'image/%' THEN 'image'
                        WHEN mime_type LIKE 'application/%' THEN 'document'
                        WHEN mime_type LIKE 'text/%' THEN 'text'
                        ELSE 'other'
                    END
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['attachments_by_type'] = $stmt->fetchAll();

            // Storage usage
            $stmt = $this->db->prepare("
                SELECT
                    SUM(file_size) as total_size,
                    AVG(file_size) as avg_size,
                    MAX(file_size) as max_size,
                    MIN(file_size) as min_size
                FROM support_ticket_attachments
                WHERE created_at BETWEEN ? AND ?
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $sizeStats = $stmt->fetch();
            $stats['storage_stats'] = [
                'total_size' => $sizeStats['total_size'],
                'total_size_formatted' => $this->formatFileSize($sizeStats['total_size']),
                'avg_size_formatted' => $this->formatFileSize($sizeStats['avg_size']),
                'max_size_formatted' => $this->formatFileSize($sizeStats['max_size']),
                'min_size_formatted' => $this->formatFileSize($sizeStats['min_size'])
            ];

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'stats' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Attachment stats failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get attachment statistics'];
        }
    }

    /**
     * Clean up orphaned files
     */
    public function cleanupOrphanedFiles()
    {
        try {
            $orphanedFiles = [];
            $files = glob($this->uploadPath . '*');

            foreach ($files as $file) {
                if (is_file($file)) {
                    $filename = basename($file);

                    // Check if file exists in database
                    $stmt = $this->db->prepare("
                        SELECT COUNT(*) as count
                        FROM support_ticket_attachments
                        WHERE stored_filename = ? OR thumbnail_path LIKE ?
                    ");

                    $stmt->execute([$filename, '%' . $filename]);
                    $exists = $stmt->fetch()['count'];

                    if ($exists == 0) {
                        $orphanedFiles[] = $file;
                        unlink($file);
                    }
                }
            }

            // Clean up thumbnail directory too
            $thumbnailFiles = glob($this->uploadPath . 'thumbnails/*');
            foreach ($thumbnailFiles as $file) {
                if (is_file($file)) {
                    $filename = basename($file);

                    $stmt = $this->db->prepare("
                        SELECT COUNT(*) as count
                        FROM support_ticket_attachments
                        WHERE thumbnail_path LIKE ?
                    ");

                    $stmt->execute(['%' . $filename]);
                    $exists = $stmt->fetch()['count'];

                    if ($exists == 0) {
                        $orphanedFiles[] = $file;
                        unlink($file);
                    }
                }
            }

            return [
                'success' => true,
                'orphaned_files_removed' => count($orphanedFiles),
                'message' => "Cleaned up " . count($orphanedFiles) . " orphaned files"
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Cleanup failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Cleanup failed'];
        }
    }

    /**
     * Validate ticket access
     */
    private function validateTicketAccess($ticketId, $userId)
    {
        $stmt = $this->db->prepare("
            SELECT user_id, assigned_agent_id
            FROM support_tickets
            WHERE id = ?
        ");

        $stmt->execute([$ticketId]);
        $ticket = $stmt->fetch();

        if (!$ticket) {
            return false;
        }

        // User owns the ticket or is assigned agent or is admin/agent
        return $ticket['user_id'] == $userId ||
               $ticket['assigned_agent_id'] == $userId ||
               $this->isAgentOrAdmin($userId);
    }

    /**
     * Check if user is agent or admin
     */
    private function isAgentOrAdmin($userId)
    {
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as count
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ? AND r.name IN ('support_agent', 'support_supervisor', 'support_admin', 'admin')
        ");

        $stmt->execute([$userId]);
        return $stmt->fetch()['count'] > 0;
    }

    /**
     * Get current file count for ticket
     */
    private function getTicketFileCount($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as count
            FROM support_ticket_attachments
            WHERE ticket_id = ?
        ");

        $stmt->execute([$ticketId]);
        return $stmt->fetch()['count'];
    }

    /**
     * Generate download URL
     */
    private function generateDownloadUrl($attachmentId)
    {
        // In a real implementation, this would generate a secure, time-limited URL
        return "/api/support/attachments/{$attachmentId}/download";
    }

    /**
     * Format file size
     */
    private function formatFileSize($bytes)
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];

        for ($i = 0; $bytes > 1024 && $i < count($units) - 1; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, 2) . ' ' . $units[$i];
    }

    /**
     * Get allowed file types
     */
    public function getAllowedFileTypes()
    {
        return $this->allowedMimeTypes;
    }

    /**
     * Update configuration
     */
    public function updateConfig($config)
    {
        if (isset($config['max_file_size'])) {
            $this->maxFileSize = $config['max_file_size'];
        }

        if (isset($config['max_files_per_ticket'])) {
            $this->maxFilesPerTicket = $config['max_files_per_ticket'];
        }

        if (isset($config['upload_path'])) {
            $this->uploadPath = $config['upload_path'];
        }

        if (isset($config['allowed_types'])) {
            $this->allowedTypes = $config['allowed_types'];
        }
    }
}
