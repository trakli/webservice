<?php

use Whilesmart\Conversations\Delivery\NullMessageDeliveryProvider;
use Whilesmart\Conversations\Enums\MessageType;
use Whilesmart\Conversations\Http\Controllers\ConversationController;
use Whilesmart\Conversations\Http\Controllers\MessageController;
use Whilesmart\Conversations\Http\Controllers\ParticipantController;
use Whilesmart\Conversations\Http\Requests\StoreConversationRequest;
use Whilesmart\Conversations\Http\Requests\StoreMessageRequest;
use Whilesmart\Conversations\Http\Requests\StoreParticipantRequest;
use Whilesmart\Conversations\Http\Requests\UpdateConversationRequest;
use Whilesmart\Conversations\Http\Resources\ConversationResource;
use Whilesmart\Conversations\Http\Resources\MessageResource;
use Whilesmart\Conversations\Http\Resources\ParticipantResource;
use Whilesmart\Conversations\Models\Conversation;
use Whilesmart\Conversations\Models\ConversationParticipant;
use Whilesmart\Conversations\Models\Message;
use Whilesmart\Conversations\Models\MessageDelivery;
use Whilesmart\Conversations\ResponseFormatters\DefaultResponseFormatter;

return [
    // The models backing each table. Override with your own (extending the
    // package models) to add fields, casts, scopes, or tenant behaviour.
    'model' => Conversation::class,
    'message_model' => Message::class,
    'delivery_model' => MessageDelivery::class,
    'participant_model' => ConversationParticipant::class,

    // Use UUID primary keys (and uuid morph columns) instead of auto-incrementing
    // integers. Must be set before the migrations run. Assumes the owner /
    // conversable / participant / author models also use UUID keys.
    'uuids' => (bool) env('CONVERSATIONS_UUIDS', false),

    'register_routes' => env('CONVERSATIONS_REGISTER_ROUTES', false),
    'route_prefix' => env('CONVERSATIONS_ROUTE_PREFIX', 'api'),
    'route_middleware' => ['api', 'auth:sanctum'],
    'route_write_middleware' => [],
    'route_actions' => ['index', 'store', 'show', 'update', 'destroy'],
    'register_message_routes' => true,
    'register_participant_routes' => true,
    'conversation_controller' => ConversationController::class,
    'message_controller' => MessageController::class,
    'participant_controller' => ParticipantController::class,

    'requests' => [
        'store_conversation' => StoreConversationRequest::class,
        'update_conversation' => UpdateConversationRequest::class,
        'store_message' => StoreMessageRequest::class,
        'store_participant' => StoreParticipantRequest::class,
    ],

    'resources' => [
        'conversation' => ConversationResource::class,
        'message' => MessageResource::class,
        'participant' => ParticipantResource::class,
    ],

    'response_formatter' => DefaultResponseFormatter::class,
    'hooks' => [],

    'table' => env('CONVERSATIONS_TABLE', 'conversations'),
    'participants_table' => env('CONVERSATIONS_PARTICIPANTS_TABLE', 'conversation_participants'),
    'messages_table' => env('CONVERSATIONS_MESSAGES_TABLE', 'messages'),
    'deliveries_table' => env('CONVERSATIONS_DELIVERIES_TABLE', 'message_deliveries'),

    'delivery' => [
        'enabled' => (bool) env('CONVERSATIONS_DELIVERY_ENABLED', false),
        'provider' => 'default',
        'providers' => [
            'default' => NullMessageDeliveryProvider::class,
        ],
        'connection' => env('CONVERSATIONS_DELIVERY_CONNECTION'),
        'queue' => env('CONVERSATIONS_DELIVERY_QUEUE'),
        'tries' => (int) env('CONVERSATIONS_DELIVERY_TRIES', 3),
        'timeout' => (int) env('CONVERSATIONS_DELIVERY_TIMEOUT', 60),
        'backoff' => [10, 60, 300],
        'lease_seconds' => (int) env('CONVERSATIONS_DELIVERY_LEASE_SECONDS', 120),
        'types' => [MessageType::Text->value],
        'recover_pending' => true,
    ],
];
