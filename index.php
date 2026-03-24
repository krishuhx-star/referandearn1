<?php
// Configuration
define('BOT_TOKEN', getenv('BOT_TOKEN') ?: 'YOUR_BOT_TOKEN_HERE');
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('WEBHOOK_URL', getenv('WEBHOOK_URL') ?: 'https://your-app.onrender.com/');

// Users file
$usersFile = __DIR__ . '/users.json';

// Logging function
function logError($message) {
    error_log(date('Y-m-d H:i:s') . " - " . $message . "\n", 3, __DIR__ . '/error.log');
}

// Load users from JSON
function loadUsers() {
    global $usersFile;
    if (!file_exists($usersFile)) {
        file_put_contents($usersFile, json_encode([]));
        chmod($usersFile, 0666);
    }
    $content = file_get_contents($usersFile);
    return json_decode($content, true) ?: [];
}

// Save users to JSON
function saveUsers($users) {
    global $usersFile;
    file_put_contents($usersFile, json_encode($users, JSON_PRETTY_PRINT));
    chmod($usersFile, 0666);
}

// Send message via Telegram API
function sendMessage($chat_id, $text, $keyboard = null) {
    $data = [
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => 'HTML'
    ];
    
    if ($keyboard) {
        $data['reply_markup'] = json_encode($keyboard);
    }
    
    $ch = curl_init(API_URL . 'sendMessage');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    
    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode != 200) {
        logError("Failed to send message: $result");
    }
    
    return $result;
}

// Get main keyboard
function getMainKeyboard() {
    return [
        'inline_keyboard' => [
            [
                ['text' => '💰 Earn', 'callback_data' => 'earn'],
                ['text' => '💳 Balance', 'callback_data' => 'balance']
            ],
            [
                ['text' => '🏆 Leaderboard', 'callback_data' => 'leaderboard'],
                ['text' => '👥 Referrals', 'callback_data' => 'referrals']
            ],
            [
                ['text' => '🏧 Withdraw', 'callback_data' => 'withdraw'],
                ['text' => '❓ Help', 'callback_data' => 'help']
            ]
        ]
    ];
}

// Set webhook
function setWebhook() {
    $webhookUrl = WEBHOOK_URL . 'index.php';
    $url = API_URL . "setWebhook?url=" . urlencode($webhookUrl);
    
    $response = file_get_contents($url);
    $result = json_decode($response, true);
    
    if ($result['ok']) {
        echo "Webhook set successfully to: $webhookUrl\n";
        echo "Response: " . print_r($result, true) . "\n";
    } else {
        echo "Failed to set webhook: " . $result['description'] . "\n";
        echo "Response: " . print_r($result, true) . "\n";
    }
}

// Handle webhook request
function handleWebhook() {
    $input = file_get_contents('php://input');
    $update = json_decode($input, true);
    
    if (!$update) {
        http_response_code(400);
        echo 'Invalid update';
        return;
    }
    
    // Log the update for debugging
    logError("Received update: " . json_encode($update));
    
    $users = loadUsers();
    
    // Handle messages
    if (isset($update['message'])) {
        $chat_id = $update['message']['chat']['id'];
        $text = $update['message']['text'] ?? '';
        $first_name = $update['message']['chat']['first_name'] ?? 'User';
        
        // Handle /start with referral
        if (strpos($text, '/start') === 0) {
            $ref_code = trim(str_replace('/start', '', $text));
            
            if (!isset($users[$chat_id])) {
                $users[$chat_id] = [
                    'balance' => 0,
                    'last_earn' => 0,
                    'referrals' => 0,
                    'ref_code' => substr(md5($chat_id . time()), 0, 8),
                    'referred_by' => null,
                    'username' => $update['message']['chat']['username'] ?? '',
                    'first_name' => $first_name,
                    'joined_date' => time()
                ];
                
                // Process referral
                if (!empty($ref_code)) {
                    $referralProcessed = false;
                    foreach ($users as $id => $user) {
                        if (isset($user['ref_code']) && $user['ref_code'] === $ref_code && $id != $chat_id) {
                            $users[$chat_id]['referred_by'] = $id;
                            $users[$id]['referrals']++;
                            $users[$id]['balance'] += 50;
                            sendMessage($id, "🎉 New referral! $first_name joined using your link.\nYou earned 50 points!\nTotal referrals: {$users[$id]['referrals']}\nNew balance: {$users[$id]['balance']}");
                            $referralProcessed = true;
                            logError("Referral processed: $id referred $chat_id");
                            break;
                        }
                    }
                    if (!$referralProcessed) {
                        logError("Invalid referral code: $ref_code");
                    }
                }
            }
            
            $msg = "Welcome $first_name to the Points Bot! 🎉\n\n" .
                   "💰 Earn 10 points every minute\n" .
                   "👥 Invite friends to earn 50 points per referral\n" .
                   "🏧 Withdraw when you reach 100 points\n\n" .
                   "Use the buttons below to get started!";
            sendMessage($chat_id, $msg, getMainKeyboard());
        } else {
            // Handle regular text messages
            $msg = "Please use the buttons below to interact with the bot. 🤖\n\n" .
                   "Available commands:\n" .
                   "/start - Restart the bot\n" .
                   "/help - Show help message";
            sendMessage($chat_id, $msg, getMainKeyboard());
        }
        
    } elseif (isset($update['callback_query'])) {
        $chat_id = $update['callback_query']['message']['chat']['id'];
        $data = $update['callback_query']['data'];
        $callback_id = $update['callback_query']['id'];
        
        // Answer callback query to remove loading state
        $ch = curl_init(API_URL . 'answerCallbackQuery');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['callback_query_id' => $callback_id]));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_exec($ch);
        curl_close($ch);
        
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => substr(md5($chat_id . time()), 0, 8),
                'referred_by' => null,
                'username' => '',
                'first_name' => '',
                'joined_date' => time()
            ];
        }
        
        switch ($data) {
            case 'earn':
                $time_diff = time() - ($users[$chat_id]['last_earn'] ?? 0);
                if ($time_diff < 60) {
                    $remaining = 60 - $time_diff;
                    $msg = "⏳ Please wait $remaining seconds before earning again!\n\n" .
                           "Next earning available in: " . gmdate("i:s", $remaining);
                } else {
                    $earn = 10;
                    $users[$chat_id]['balance'] += $earn;
                    $users[$chat_id]['last_earn'] = time();
                    $msg = "✅ You earned $earn points!\n\n" .
                           "💰 New balance: {$users[$chat_id]['balance']} points\n" .
                           "📊 Total earned: {$users[$chat_id]['balance']} points\n\n" .
                           "Come back in 1 minute to earn more!";
                }
                break;
                
            case 'balance':
                $msg = "💳 <b>Your Balance</b>\n\n" .
                       "━━━━━━━━━━━━━━━━━━━━━\n" .
                       "💰 Points Balance: <b>{$users[$chat_id]['balance']}</b>\n" .
                       "👥 Referrals: <b>{$users[$chat_id]['referrals']}</b>\n" .
                       "━━━━━━━━━━━━━━━━━━━━━\n\n" .
                       "💡 Tip: Invite friends to earn 50 points per referral!";
                break;
                
            case 'leaderboard':
                $sorted = [];
                foreach ($users as $id => $user) {
                    if (isset($user['balance'])) {
                        $sorted[$id] = [
                            'balance' => $user['balance'],
                            'name' => $user['first_name'] ?? $id,
                            'referrals' => $user['referrals'] ?? 0
                        ];
                    }
                }
                arsort($sorted);
                $top = array_slice($sorted, 0, 10, true);
                $msg = "🏆 <b>Top 10 Earners Leaderboard</b>\n\n";
                $i = 1;
                $currentRank = 0;
                $currentBalance = null;
                $rank = 1;
                
                foreach ($top as $id => $userData) {
                    $balance = $userData['balance'];
                    $name = htmlspecialchars($userData['name']);
                    $referrals = $userData['referrals'];
                    
                    // Medal emojis for top 3
                    $medal = '';
                    if ($i == 1) $medal = '🥇 ';
                    elseif ($i == 2) $medal = '🥈 ';
                    elseif ($i == 3) $medal = '🥉 ';
                    
                    $msg .= "$medal<b>$i.</b> $name\n";
                    $msg .= "   💰 $balance points | 👥 $referrals referrals\n";
                    
                    // Add divider after each entry except last
                    if ($i < count($top)) {
                        $msg .= "   ━━━━━━━━━━━━━━━━━━━━━\n";
                    }
                    
                    $i++;
                    
                    // Check user's rank
                    if ($id == $chat_id) {
                        $currentRank = $rank;
                        $currentBalance = $balance;
                    }
                    $rank++;
                }
                
                // Show user's rank if not in top 10
                if ($currentRank == 0 && isset($users[$chat_id]['balance'])) {
                    $allBalances = [];
                    foreach ($users as $id => $user) {
                        if (isset($user['balance'])) {
                            $allBalances[$id] = $user['balance'];
                        }
                    }
                    arsort($allBalances);
                    $userRank = array_search($chat_id, array_keys($allBalances)) + 1;
                    $userBalance = $users[$chat_id]['balance'];
                    
                    $msg .= "\n━━━━━━━━━━━━━━━━━━━━━\n";
                    $msg .= "📊 <b>Your Position</b>\n";
                    $msg .= "🏅 Rank: #$userRank\n";
                    $msg .= "💰 Points: $userBalance\n";
                    $msg .= "🎯 Need " . (($userRank > 1 ? ($allBalances[array_keys($allBalances)[$userRank-2]] - $userBalance + 1) : 0)) . " more points to reach next rank!";
                }
                break;
                
            case 'referrals':
                $referralLink = "https://t.me/" . basename(BOT_TOKEN) . "?start={$users[$chat_id]['ref_code']}";
                $msg = "👥 <b>Referral System</b>\n\n" .
                       "━━━━━━━━━━━━━━━━━━━━━\n" .
                       "🔑 Your Referral Code:\n" .
                       "<code>{$users[$chat_id]['ref_code']}</code>\n\n" .
                       "📎 Invite Link:\n" .
                       "<code>$referralLink</code>\n\n" .
                       "👥 Total Referrals: <b>{$users[$chat_id]['referrals']}</b>\n" .
                       "💰 Points Earned: <b>" . ($users[$chat_id]['referrals'] * 50) . "</b>\n" .
                       "━━━━━━━━━━━━━━━━━━━━━\n\n" .
                       "✨ <b>How it works:</b>\n" .
                       "• Share your link with friends\n" .
                       "• Each friend who joins earns you 50 points\n" .
                       "• No limit on referrals!\n\n" .
                       "💡 Share this link on social media, groups, or with friends!";
                break;
                
            case 'withdraw':
                $min = 100;
                if ($users[$chat_id]['balance'] < $min) {
                    $needed = $min - $users[$chat_id]['balance'];
                    $msg = "🏧 <b>Withdrawal</b>\n\n" .
                           "━━━━━━━━━━━━━━━━━━━━━\n" .
                           "❌ Insufficient Balance\n\n" .
                           "💰 Your Balance: <b>{$users[$chat_id]['balance']}</b>\n" .
                           "🎯 Minimum Required: <b>$min</b>\n" .
                           "📊 Needed: <b>$needed</b> more points\n" .
                           "━━━━━━━━━━━━━━━━━━━━━\n\n" .
                           "💡 Tip: Earn points every minute or invite friends to reach the minimum faster!";
                } else {
                    $amount = $users[$chat_id]['balance'];
                    $users[$chat_id]['balance'] = 0;
                    $msg = "🏧 <b>Withdrawal Request Submitted</b>\n\n" .
                           "━━━━━━━━━━━━━━━━━━━━━\n" .
                           "✅ Amount: <b>$amount points</b>\n" .
                           "⏱️ Processing Time: 24-48 hours\n" .
                           "━━━━━━━━━━━━━━━━━━━━━\n\n" .
                           "📝 Your withdrawal request has been recorded.\n" .
                           "Our team will process it soon and contact you.\n\n" .
                           "Thank you for using our bot! 🙏";
                    
                    // Log withdrawal request
                    logError("Withdrawal request - User: $chat_id, Amount: $amount");
                }
                break;
                
            case 'help':
                $msg = "❓ <b>Help & Information</b>\n\n" .
                       "━━━━━━━━━━━━━━━━━━━━━\n" .
                       "🎮 <b>Available Commands:</b>\n" .
                       "• <b>💰 Earn</b> - Get 10 points every minute\n" .
                       "• <b>💳 Balance</b> - Check your points\n" .
                       "• <b>🏆 Leaderboard</b> - View top earners\n" .
                       "• <b>👥 Referrals</b> - Invite friends & earn\n" .
                       "• <b>🏧 Withdraw</b> - Cash out your points\n" .
                       "━━━━━━━━━━━━━━━━━━━━━\n\n" .
                       "📋 <b>Rules:</b>\n" .
                       "• Maximum 10 points per minute\n" .
                       "• Minimum withdrawal: 100 points\n" .
                       "• Referral bonus: 50 points per friend\n" .
                       "• No spam or abuse allowed\n\n" .
                       "🎯 <b>Tips to earn more:</b>\n" .
                       "• Check in every hour to collect points\n" .
                       "• Share your referral link with friends\n" .
                       "• Join groups and share your link\n\n" .
                       "🆘 Need more help? Contact @SupportBot";
                break;
                
            default:
                $msg = "Unknown command. Please use the buttons below.";
                break;
        }
        
        sendMessage($chat_id, $msg, getMainKeyboard());
    } elseif (isset($update['my_chat_member'])) {
        // Handle bot added/removed from groups
        $chat_id = $update['my_chat_member']['chat']['id'];
        $new_status = $update['my_chat_member']['new_chat_member']['status'];
        
        if ($new_status == 'member' || $new_status == 'administrator') {
            sendMessage($chat_id, "Thanks for adding me to this group! 🤖\nUse the buttons below to interact with me.", getMainKeyboard());
        }
    }
    
    saveUsers($users);
    
    // Return success response
    http_response_code(200);
    echo 'OK';
}

// Main execution - Check if running from CLI or web
if (php_sapi_name() === 'cli') {
    // CLI mode - set webhook
    echo "Setting up webhook...\n";
    setWebhook();
} else {
    // Web mode - handle webhook
    handleWebhook();
}
?>