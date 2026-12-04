<?php
declare(strict_types=1);

require_once '../logic/stock_be.php';

header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        throw new RuntimeException('Method not allowed.');
    }

    $authUser = requireAuth();
    $userId = (int)($authUser['user_id'] ?? 0);

    if (
        $userId <= 0 ||
        (
            !check_user_permission($userId, 'root_access') &&
            !check_user_permission($userId, 'system_admin')
        )
    ) {
        http_response_code(403);
        throw new RuntimeException('Permission denied.');
    }

    $conversationId = (int)(
        $_POST['conversation_id'] ?? 0
    );

    if ($conversationId <= 0) {
        http_response_code(400);
        throw new InvalidArgumentException(
            'Invalid conversation ID.'
        );
    }

    $repository = new \App\AiSales\SalesMessageRepository();

    $markedUnread = $repository->markConversationAsUnread(
        $userId,
        $conversationId
    );

    echo json_encode([
        'success' => true,
        'conversation_id' => $conversationId,
        'marked_unread' => $markedUnread
    ]);

} catch (Throwable $e) {
    $status = http_response_code();

    if (!in_array($status, [400, 401, 403, 405], true)) {
        http_response_code(500);
        error_log('[AI Sales] ' . $e->getMessage());
    }

    echo json_encode([
        'success' => false,
        'message' => http_response_code() >= 500
            ? 'Internal server error.'
            : $e->getMessage()
    ]);
}
