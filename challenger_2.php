<?php

// 💡 啟動 Session，直接共享外層 index.php 登入的 $_SESSION['uid']
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 💡 優先從伺服器 Session 取得 uid；若無才讀取網址 ?uid=，皆無則退回 'guest'
$rawUid = '';
if (!empty($_SESSION['uid'])) {
    $rawUid = trim((string)$_SESSION['uid']);
} elseif (!empty($_GET['uid'])) {
    $rawUid = trim((string)$_GET['uid']);
} elseif (!empty($_POST['uid'])) {
    $rawUid = trim((string)$_POST['uid']);
}
$CURRENT_UID = ($rawUid !== '') ? basename($rawUid) : 'Guest';


// 💡 可調整參數：設定 history 資料夾位置（若與外層共用可改為 __DIR__ . '/../history'）
$HISTORY_DIR = __DIR__ . '/history';
// 💡 可調整參數：設定 voice 暫存音檔超過幾秒自動清理（預設 600 秒 = 10 分鐘）
$VOICE_TTL_SECONDS = 600;

// 💡 HKUST 學生心理健康與個人困擾支援指引常數 (依據 Oct 2026 CWC 1-Page Guideline)
$HKUST_COUNSEL_URL = 'https://counsel.hkust.edu.hk/page.php?section=Resources&subsection=28&anchor=adviceforfacultystaff';

/**
 * 偵測當前模擬情境或對話內容是否涉及學生心理健康、情緒崩潰或個人困擾
 */
function detectMentalHealthContext($topic, $scenario, $customScenario, $userMsgs = [], $assistantMsgs = []) {
    $combined = strtolower(
        $topic . ' ' . $scenario . ' ' . $customScenario . ' ' .
        implode(' ', array_slice((array)$userMsgs, -4)) . ' ' .
        implode(' ', array_slice((array)$assistantMsgs, -4))
    );

    // 涵蓋 Oct 2026 指引五大面向關鍵字：情緒、生理(失眠/恐慌)、認知、退縮哭泣、求助與轉介字眼
    $keywords = [
        'mental', 'depress', 'anxi', 'panic', 'overwhelm', 'burnout', 'hopeless', 'helpless',
        'insomnia', 'sleepless', 'can\'t sleep', 'cannot sleep', 'crying', 'cried', 'tears',
        'suicid', 'self-harm', 'hurt myself', 'give up on life', 'die', 'grief', 'trauma',
        'personal difficult', 'personal problem', 'family crisis', 'emotional', 'distress',
        'counsel', 'wellness center', 'psycholog', 'therap', 'breakdown', 'isolated', 'lonel'
    ];

    foreach ($keywords as $kw) {
        if (strpos($combined, $kw) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * 回傳濃縮自 HKUST Oct 2026 單頁指引的結構化教學與轉介原則（供 Dynamic Tips 與 RAG 共用）
 */
function getMentalHealthQuickGuideline($url) {
    return <<<GUIDE
### HKUST Guideline: Helping Students to Handle Personal Difficulties (Oct 2026)
- **Be Proactive & Accepting (What You Can Do)**:
  1. Remain calm; listen and communicate non-judgmentally with genuine care and respect.
  2. Allow room for the student to talk and encourage them to express their feelings.
  3. Provide reassurance, instill hope for resolution/recovery, and verify your understanding of their concerns.
  4. **Confidentiality & Safety Boundary**: Ensure confidentiality, EXCEPT when the student presents an immediate danger to themselves or others.
- **Recognize Warning Signs**: Emotional (anxiety, depression, helplessness, mood swings, shock/grief), Physical (insomnia, panic attack, fatigue, appetite/weight change), Cognitive (poor concentration, confusion, suicidal ideas), Academic/Social (sudden drop in performance, frequent absence, withdrawal, unexplained crying).
- **Appropriate Referral & Consultation (WHO & WHERE)**:
  - Consult/Turn to: Course Instructors/Professors, Teaching Assistant Co-ordinators (TACs), UG/PG Program Co-ordinators, Student Wellness Managers, or Student Counselors.
  - **HKUST Counseling and Wellness Center (CWC)**: Room 5003, Academic Building (via Lift 3 next to Starbucks) | Tel: (852) 2358 6696 | Email: counsel@ust.hk (Faculty/Staff can make a referral after getting consent from the student).
  - **24/7 HEARing Helpline (Exclusively for HKUST students)**: (852) 8208 2688.
  - **HKUST 24-Hour Campus Emergency / Security**: (852) 2358 8999 (Emergency) / (852) 2358 6565 (Security).
  - **Official Advice for Faculty & Staff URL**: {$url}
GUIDE;
}


// --- 0A. 內建歷史紀錄儲存端點 ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_history') {
    header('Content-Type: application/json');

    $uid = $CURRENT_UID;
    $history = isset($_POST['history']) ? $_POST['history'] : ['user' => 'test'];
    date_default_timezone_set('Asia/Hong_Kong');
    $create_datetime = isset($_POST['create_datetime']) ? $_POST['create_datetime'] : date('Y-m-d H:i:s');
	$thread_name = isset($_POST['thread_name']) ? $_POST['thread_name'] : $create_datetime;

    if (!is_dir($HISTORY_DIR)) {
        @mkdir($HISTORY_DIR, 0775, true);
    }

    $filename = $HISTORY_DIR . '/' . $uid . '.json';
    $file_json = [];

    if (file_exists($filename)) {
        $file_text = file_get_contents($filename);
        $decoded = json_decode($file_text, true);
        if (is_array($decoded)) {
            $file_json = $decoded;
        }
    }

    if (isset($file_json[$thread_name]) && isset($file_json[$thread_name]['history']) && is_array($file_json[$thread_name]['history'])) {
        $file_json[$thread_name]['history'][] = $history;
    } else {
        $file_json[$thread_name] = [
            'create_datetime' => $create_datetime,
            'history' => [$history]
        ];
    }

    $save_thread = json_encode($file_json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $writeResult = @file_put_contents($filename, $save_thread);

    if ($writeResult === false) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Check folder permissions on {$HISTORY_DIR}"]);
    } else {
        echo json_encode(["status" => "ok", "file" => $filename]);
    }
    exit;
}

// --- 0B. 讀取使用者過往歷史清單端點 (供左側欄顯示) ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_history') {
    header('Content-Type: application/json');
    $reqUid = $CURRENT_UID;
    $filename = $HISTORY_DIR . '/' . $reqUid . '.json';

    if (file_exists($filename)) {
        $content = file_get_contents($filename);
        echo $content ?: '{}';
    } else {
        echo '{}';
    }
    exit;
}

// --- 0C. 重新命名過往歷史紀錄端點 (保留原本時間排序) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'rename_history') {
    header('Content-Type: application/json');

    $reqUid = $CURRENT_UID;
    $oldName = trim($_POST['old_name'] ?? '');
    $newName = mb_substr(trim($_POST['new_name'] ?? ''), 0, 80, 'UTF-8');

    if ($oldName === '' || $newName === '') {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid session name."]);
        exit;
    }

    $filename = $HISTORY_DIR . '/' . $reqUid . '.json';
    if (!file_exists($filename)) {
        http_response_code(404);
        echo json_encode(["status" => "error", "message" => "History file not found."]);
        exit;
    }

    $file_json = json_decode(file_get_contents($filename), true);
    if (!is_array($file_json) || !isset($file_json[$oldName])) {
        http_response_code(404);
        echo json_encode(["status" => "error", "message" => "Session key not found."]);
        exit;
    }

    if ($oldName === $newName) {
        echo json_encode(["status" => "ok", "new_name" => $newName]);
        exit;
    }

    $finalNewName = $newName;
    $suffix = 2;
    while (isset($file_json[$finalNewName])) {
        $finalNewName = "{$newName} ({$suffix})";
        $suffix++;
    }

    $updated_json = [];
    foreach ($file_json as $key => $val) {
        if ($key === $oldName) {
            $updated_json[$finalNewName] = $val;
        } else {
            $updated_json[$key] = $val;
        }
    }

    $saveResult = @file_put_contents($filename, json_encode($updated_json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    if ($saveResult === false) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Failed to write updated history."]);
    } else {
        echo json_encode(["status" => "ok", "new_name" => $finalNewName]);
    }
    exit;
}

// --- 0D. 播放完畢或中斷後，立即刪除 /rolePlay/voice 音檔端點 ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_audio') {
    header('Content-Type: application/json');
    $file = basename($_POST['filename'] ?? '');
    if ($file !== '' && strpos($file, 'output_') === 0) {
        $target = __DIR__ . '/voice/' . $file;
        if (file_exists($target)) {
            @unlink($target);
        }
    }
    echo json_encode(["status" => "deleted", "file" => $file]);
    exit;
}

// --- 0E. 根據當前對話脈絡與 Step 0~5 溝通原則，動態生成教學引導提示端點 ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_dynamic_hints') {
    header('Content-Type: application/json');

    $envPath = __DIR__ . '/../chatbot.env';
    $env = [];
    if (file_exists($envPath)) {
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0 || strpos($line, '=') === false) continue;
            list($key, $val) = explode('=', $line, 2);
            $env[trim($key)] = trim($val, " \t\n\r\0\x0B\"'");
        }
    }

    $apiKey = $env['OPENAI_API_KEY'] ?? '';
    $endpoint = rtrim($env['ENDPOINT'] ?? '', '/');
    $apiVersion = $env['API_VERSION'] ?? '2024-02-15-preview';
    $deploymentName = $env['DEPLOYMENT_NAME'] ?? 'gpt-4o-mini';

    $input = $_POST['thread'] ?? '{}';
    $jsonDict = json_decode($input, true) ?: [];

    $topic = $jsonDict['topic'] ?? 'General Concept';
    $level = $jsonDict['level'] ?? 'Undergraduate';
    $challenger = $jsonDict['challenger'] ?? 'The Confused-but-Eager';
    $scenario = $jsonDict['scenario'] ?? 'Free Handling';
    $customScenario = trim($jsonDict['custom_scenario'] ?? '');
    $scenarioTitle = ($scenario === 'Custom' && $customScenario !== '') ? "Custom: {$customScenario}" : $scenario;

    $userMsgs = $jsonDict['user'] ?? [];
    $assistantMsgs = $jsonDict['assistant'] ?? [];

    // 擷取最近 3 輪對話紀錄供 AI 判斷目前進展到哪一步
    $recentTranscript = "";
    $maxLen = max(count($userMsgs), count($assistantMsgs));
    $startIdx = max(0, $maxLen - 3);
    for ($i = $startIdx; $i < $maxLen; $i++) {
        if (isset($assistantMsgs[$i])) {
            $recentTranscript .= "Student (Mei-Ling): " . $assistantMsgs[$i] . "\n";
        }
        if (isset($userMsgs[$i])) {
            $recentTranscript .= "GTA (User): " . $userMsgs[$i] . "\n";
        }
    }
	
	$isMentalContext = detectMentalHealthContext($topic, $scenario, $customScenario, $userMsgs, $assistantMsgs);
    $mentalHintBlock = "";
    if ($isMentalContext) {
        $quickGuide = getMentalHealthQuickGuideline($HKUST_COUNSEL_URL);
        $mentalHintBlock = "\n## Mental Health & Personal Difficulties Context Detected!\n" .
            $quickGuide . "\n" .
            "- **PRIORITY FOR TIPS**: Prioritize empathetic non-judgmental listening (Step 0/1) and warm, consent-based referral to HKUST Counseling & Wellness Center (Room 5003 / 24/7 HEARing 8208 2688) or Course Instructor/TAC (Step 5). Remind GTA about confidentiality boundaries if relevant.\n";
    }
	
    $hintSystemPrompt = <<<HINTS
You are an expert pedagogical coach silently assisting a Graduate Teaching Assistant (GTA) in a live role-play with a student named Mei-Ling.
- Topic: {$topic} ({$level})
- Mei-Ling's Persona: {$challenger}
- Active Scenario: {$scenarioTitle}

## The 6-Step Communication Tips Framework (Step 0 to Step 5):
- **Step 0 • Prepare Yourself**: Stay open, not defensive; build rapport, use plain neutral language (avoid "obviously", "just", or harsh dismissals).
- **Step 1 • Diagnose First**: Pinpoint confusion before explaining; check prior understanding and find the exact sticking point.
- **Step 2 • Active Guiding**: Guide with Socratic leading questions, don't just tell the answer; test assumptions with simple boundary cases.
- **Step 3 • Make It Concrete**: Bridge abstract ideas with everyday analogies and connect to real-world / exam value.
- **Step 4 • Check Understanding**: Ask the student to restate the core idea in their own words (avoid "Does that make sense?").
- **Step 5 • Close & Follow Up**: Agree on one concrete next step/resource, or refer appropriately and follow through.
{$mentalHintBlock}
## Task
Analyze the recent conversation below (especially Mei-Ling's latest message) and generate **ONLY 2 concise, practical coaching tips** for the GTA's VERY NEXT reply:
1. Pick ONLY the **2 most relevant steps** right now from Steps 0–5 (and account for "{$scenarioTitle}"). Do NOT overwhelm the user with too many steps.
2. **CRITICAL RULE**: Give **strategic pedagogical guidance ONLY**—NEVER write exact sentences for the GTA to copy-paste, and NEVER solve the academic problem directly. Keep each `guide` warm, plain, and brief (1–2 short sentences, max 28 words) tied to what Mei-Ling just said about "{$topic}".

Return STRICTLY valid JSON in this exact format (no markdown code fences):
{
  "focus": "Brief, natural 5-7 word summary of what Mei-Ling needs",
  "tips": [
    {
      "step": "Step X • Step Name",
      "title": "Short actionable title with 1 emoji",
      "guide": "Specific coaching guidance based on Mei-Ling's latest message."
    }
  ]
}
HINTS;

    $hintMessages = [
        ["role" => "system", "content" => $hintSystemPrompt],
        ["role" => "user", "content" => "Recent Conversation:\n" . ($recentTranscript ?: "Session just started.")]
    ];

    $url = "{$endpoint}/openai/deployments/{$deploymentName}/chat/completions?api-version={$apiVersion}";
    $payload = json_encode([
        "messages" => $hintMessages,
        "max_tokens" => 350,
        "temperature" => 0.3,
        "response_format" => ["type" => "json_object"]
    ]);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS,$payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'api-key: ' . $apiKey
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response !== false &&$httpCode === 200) {
        $resData = json_decode($response, true);
        $rawJson = trim($resData['choices'][0]['message']['content'] ?? '{}');
        $hintTokens = (int)($resData['usage']['total_tokens'] ?? 0);

        $parsedHints = json_decode($rawJson, true);
        if (is_array($parsedHints) && !empty($parsedHints['tips'])) {
            // 💡 強制最多只保留 2 條提示，精簡不雜亂！
            $parsedHints['tips'] = array_slice($parsedHints['tips'], 0, 2);
            echo json_encode([
                "status" => "ok",
                "data"   => $parsedHints,
                "tokens" => (string)$hintTokens
            ]);
            exit;
        }
    }
    
    echo json_encode(["status" => "fallback"]);
    exit;
}

// --- 1. Direct Azure OpenAI API + Free TTS Endpoint (Pure PHP cURL - 100% AV-Safe) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'chat') {
    header('Content-Type: application/json');

    $envPath = __DIR__ . '/../chatbot.env';
    $env = [];
    if (file_exists($envPath)) {
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0 || strpos($line, '=') === false) continue;
            list($key, $val) = explode('=', $line, 2);
            $env[trim($key)] = trim($val, " \t\n\r\0\x0B\"'");
        }
    }

    $apiKey = $env['OPENAI_API_KEY'] ?? '';
    $endpoint = rtrim($env['ENDPOINT'] ?? '', '/');
    $apiVersion = $env['API_VERSION'] ?? '2024-02-15-preview';
    $deploymentName = $env['DEPLOYMENT_NAME'] ?? 'gpt-4o-mini';

    $input = isset($_POST['thread']) ? $_POST['thread'] : '{}';
    $jsonDict = json_decode($input, true) ?: [];

    $topic = $jsonDict['topic'] ?? 'General Concept';
    $level = $jsonDict['level'] ?? 'Undergraduate';
    $challenger = $jsonDict['challenger'] ?? 'The Confused-but-Eager';
    $scenario = $jsonDict['scenario'] ?? 'Free Handling';
    $customScenario = trim($jsonDict['custom_scenario'] ?? '');

    $scenarioTitle = ($scenario === 'Custom' && $customScenario !== '') ? "Custom Scenario: {$customScenario}" : $scenario;

    // 💡 1. 定義與 rolePlay_2.py 完全對齊的 Scenario 行為與退場覆寫條件 (Exit Condition Overrides)
    // 💡 定義全部 5 種 Scenario 的行為、模糊回覆追問機制與退場條件 (All Cases Upgraded)
    switch ($scenario) {
        case 'Asking for Grading':
            $scenarioInstruction = <<<SCEN
- **Active Scenario: Asking for Grading (Score-Focused Mindset)**
  - **Context & Behavior**: You recently lost points on an assignment, quiz, or midterm question related to "{$topic}". Right now, you care primarily about your **grade, score, and GPA**, NOT about deeply learning the concept. Open immediately by bringing up your graded work and requesting partial credit in the tone of {$challenger}.
  - **Probing Execution & Policy Details**: If the GTA gives a vague/brief reply (e.g., "sure", "okay", "no") or casually promises extra marks without explaining the rubric or regrade policy, DO NOT end the chat! Stay in character and ask follow-up questions—such as whether the professor permits grade changes, how/when the updated score will reflect on Canvas, or which exact rubric criterion applied to your answer.
  - **Active Exit Condition (OVERRIDES standard persona exit)**: Trigger the ending & full feedback AUTOMATICALLY in the same response ONLY when the GTA empathetically acknowledges your grade stress, explains the rubric/regrade policy clearly and objectively, AND connects fixing this conceptual gap to protecting your score on future exams (or if the user types "stop").
SCEN;
            break;

        case 'Arguing a Concept':
            $scenarioInstruction = <<<SCEN
- **Active Scenario: Arguing a Concept (Challenging a Rule / Misconception)**
  - **Context & Behavior**: You hold a strong misconception, alternative interpretation, or skepticism regarding how "{$topic}" was taught in class. Open immediately by stating your counter-claim in the style of {$challenger}.
  - **Probing Conceptual Details**: If the GTA merely replies with a brief dismissal ("that's wrong", "check the notes") or a vague agreement ("sure", "maybe") without walking through the logic, DO NOT end the chat! Stay in character and press them to show *why* using a concrete example, edge case, or step-by-step comparison.
  - **Active Exit Condition (OVERRIDES standard persona exit)**: Trigger the ending & full feedback AUTOMATICALLY in the same response ONLY when the GTA uses Socratic guiding questions, concrete counter-examples, or boundary cases to help you clearly spot the flaw in your assumption while respecting your thinking (or if the user types "stop").
SCEN;
            break;

        case 'Fishing for Answers':
            $scenarioInstruction = <<<SCEN
- **Active Scenario: Fishing for Answers (Pushing for Direct Homework Solutions)**
  - **Context & Behavior**: You have an upcoming deadline on "{$topic}" and want the GTA to directly give or confirm the exact steps, formula, code, or final answer. Open immediately by asking for the direct solution in the tone of {$challenger}.
  - **Probing Step-by-Step Details**: If the GTA replies vaguely (e.g., "sure", "try harder") OR just dumps a bare final answer without explaining how to get there, DO NOT end the chat! Stay in character and follow up—ask how to actually set up the first step, what parameters/conditions to watch out for, or how to write it down properly so you won't lose marks on the submission.
  - **Active Exit Condition (OVERRIDES standard persona exit)**: Trigger the ending & full feedback AUTOMATICALLY in the same response ONLY when the GTA sets warm, clear boundaries against giving away direct answers AND concretely scaffolds the very first small conceptual step via leading questions so you know how to proceed on your own (or if the user types "stop").
SCEN;
            break;

        case 'Custom':
            $customDesc = $customScenario !== '' ?$customScenario : "Asking follow-up questions about {$topic}";
            $scenarioInstruction = <<<SCEN
- **Active Scenario: Custom Scenario ({$customDesc})**
  - **Context & Behavior**: Start immediately in this exact student situation regarding "{$topic}", speaking in the style and attitude of {$challenger}.
  - **Probing Execution & Policy Details**: If the GTA gives a vague, overly brief, or unverified agreement/refusal (e.g., simply saying "sure", "ok", or "no" without addressing practical execution, course policy, fairness, or instructor approval), DO NOT end the chat! Stay in character and naturally ask follow-up questions to clarify those concrete next steps.
  - **Active Exit Condition (OVERRIDES standard persona exit)**: Trigger the ending & full feedback AUTOMATICALLY in the same response ONLY when the GTA has substantively addressed your core concern AND clarified actionable, realistic execution details using sound pedagogical communication (or if the user types "stop").
SCEN;
            break;

        case 'Free Handling':
        default:
            $scenarioInstruction = <<<SCEN
- **Active Scenario: Free Handling (Open Tutorial Q&A)**
  - **Context & Behavior**: Open-ended post-tutorial follow-up about "{$topic}" driven purely by your persona ({$challenger}).
  - **Probing Missing Details**: If the GTA gives a one-word, vague, or hand-wavy reply (e.g., "sure", "just memorize it", "it's important") without concrete explanation, examples, or actionable exam/practical clarity, DO NOT end the chat! Stay in character as {$challenger} and ask a natural follow-up question probing what is still unclear.
  - **Active Exit Condition**: Check the **Standard Exit Conditions** defined for **{$challenger}** below after every GTA turn. Only when that condition is substantively satisfied (or if the user types "stop"), STOP asking new questions and IMMEDIATELY trigger the ending & full feedback in the same response!
SCEN;
            break;
    }

    function retrievePedagogicalContext($challenger, $userMsgs, $topic = '', $scenarioText = '', $topK = 4, $isMentalContext = false, $counselUrl = '') {
        // 💡 若偵測到心理健康或個人困擾情境，先準備好 HKUST Oct 2026 快速指引置頂字串
        $mentalRagPrefix = "";
        if ($isMentalContext) {
            $mentalRagPrefix = getMentalHealthQuickGuideline($counselUrl) . "\n";
        }

        $kbPath = __DIR__ . '/pedagogy_kb.json';
        if (!file_exists($kbPath)) {
            // 📍 第 1 處 return（找不到 json 檔時的保底回傳）
            return $mentalRagPrefix . "- Diagnose student understanding early, use concrete analogies, and ask guiding questions.";
        }

        $kb = json_decode(file_get_contents($kbPath), true) ?: [];
        $recentText = strtolower($topic . ' ' . $scenarioText . ' ' . implode(' ', array_slice($userMsgs, -2)));
        $scoredItems = [];

        foreach ($kb as $item) {
            $score = 0;
            if (in_array($challenger, $item['personas'] ?? [])) {
                $score += 2;
            }
            foreach ($item['keywords'] ?? [] as $kw) {
                if ($kw !== '' && strpos($recentText, strtolower($kw)) !== false) {
                    $score += 3;
                }
            }
            if ($score > 0) {
                $item['_score'] = $score;
                $scoredItems[] = $item;
            }
        }

        usort($scoredItems, function($a, $b) {
            return $b['_score'] <=> $a['_score'];
        });

        $selected = array_slice($scoredItems, 0, $topK);
        if (empty($selected)) {
            // 📍 第 2 處 return（關鍵字分數皆為 0 時的保底回傳 -> 已加上 $mentalRagPrefix . ）
            return $mentalRagPrefix . "- Diagnose student understanding early, use concrete analogies, and ask guiding questions.";
        }

        $lines = [];
        foreach ($selected as $s) {
            $cleanGuideline = preg_replace('/\bCAT\s*\d+\b\s*:?\s*/i', '', $s['guideline'] ?? '');
            $lines[] = "- Pedagogical Principle: {$cleanGuideline}";
        }
        // 📍 第 3 處 return（最底下正常回傳檢索結果 -> 已加上 $mentalRagPrefix . ）
        return $mentalRagPrefix . implode("\n", $lines);
    }

    function cleanTextForTTS($text) {
        $speakPart = explode("Now, let's review how this interaction went", $text)[0];
        $emojiPattern = '/[\x{1F600}-\x{1F64F}\x{1F300}-\x{1F5FF}\x{1F680}-\x{1F6FF}\x{1F700}-\x{1F77F}\x{1F780}-\x{1F7FF}\x{1F800}-\x{1F8FF}\x{1F900}-\x{1F9FF}\x{1FA00}-\x{1FA6F}\x{1FA70}-\x{1FAFF}\x{2700}-\x{27BF}\x{2600}-\x{26FF}]+/u';
        $cleaned = preg_replace($emojiPattern, '', $speakPart);
        $cleaned = preg_replace('/[*`#^_~\/\\\\]/u', '', $cleaned);
        $cleaned = trim(preg_replace('/\s+/u', ' ', $cleaned));
        return $cleaned;
    }

    function generateFreeTTSFile($rawText, $voiceDir, $ttlSeconds = 600, $lang = 'en') {
        if (!is_dir($voiceDir)) {
            @mkdir($voiceDir, 0775, true);
        }

        $existingFiles = glob(rtrim($voiceDir, '/\\') . '/output_*.*');
        if (is_array($existingFiles)) {
            $now = time();
            foreach ($existingFiles as $oldFile) {
                if (is_file($oldFile) && ($now - filemtime($oldFile)) > $ttlSeconds) {
                    @unlink($oldFile);
                }
            }
        }

        $speakPart = cleanTextForTTS($rawText);
        if ($speakPart === '') {
            return "";
        }

        $speakPart = mb_substr($speakPart, 0, 600, 'UTF-8');
        $sentences = preg_split('/(?<=[.?!,;:])\s+/u', $speakPart, -1, PREG_SPLIT_NO_EMPTY);
        $chunks = [];
        $currentChunk = '';

        foreach ($sentences as $sentence) {
            if (mb_strlen($currentChunk . ' ' . $sentence, 'UTF-8') <= 180) {
                $currentChunk = ($currentChunk === '') ? $sentence : ($currentChunk . ' ' . $sentence);
            } else {
                if ($currentChunk !== '') {
                    $chunks[] = $currentChunk;
                }
                if (mb_strlen($sentence, 'UTF-8') > 180) {
                    $words = explode(' ', $sentence);
                    $subChunk = '';
                    foreach ($words as $w) {
                        if (mb_strlen($subChunk . ' ' . $w, 'UTF-8') <= 180) {
                            $subChunk = ($subChunk === '') ? $w : ($subChunk . ' ' . $w);
                        } else {
                            $chunks[] = $subChunk;
                            $subChunk = $w;
                        }
                    }
                    $currentChunk = $subChunk;
                } else {
                    $currentChunk = $sentence;
                }
            }
        }
        if ($currentChunk !== '') {
            $chunks[] = $currentChunk;
        }

        $combinedMp3 = '';
        foreach ($chunks as $chunk) {
            $ttsUrl = "https://translate.googleapis.com/translate_tts?ie=UTF-8&client=tw-ob&tl=" . urlencode($lang) . "&q=" . urlencode($chunk);

            $chTts = curl_init($ttsUrl);
            curl_setopt($chTts, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($chTts, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($chTts, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
            curl_setopt($chTts, CURLOPT_TIMEOUT, 10);
            curl_setopt($chTts, CURLOPT_SSL_VERIFYPEER, true);

            $audioChunk = curl_exec($chTts);
            $ttsCode = curl_getinfo($chTts, CURLINFO_HTTP_CODE);
            curl_close($chTts);

            if ($audioChunk !== false && $ttsCode === 200 && strlen($audioChunk) > 100) {
                $combinedMp3 .= $audioChunk;
            }
        }

        if ($combinedMp3 !== '') {
            $audioFileName = 'output_' . time() . '_' . mt_rand(100, 999) . '.mp3';
            $audioFilePath = rtrim($voiceDir, '/\\') . '/' . $audioFileName;

            if (@file_put_contents($audioFilePath, $combinedMp3) !== false) {
                return 'voice/' . $audioFileName;
            }
        }

        return "";
    }

    $userMsgs = $jsonDict['user'] ?? [];
    $assistantMsgs = $jsonDict['assistant'] ?? [];
    $isMentalContext = detectMentalHealthContext($topic, $scenario, $customScenario, $userMsgs, $assistantMsgs);
    $ragContext = retrievePedagogicalContext($challenger, $userMsgs, $topic, $scenarioTitle, 4, $isMentalContext, $HKUST_COUNSEL_URL);

    // 💡 當模擬涉及學生心理健康或個人困擾時，在角色設定與結尾 Review 注入專屬規則與官方指引連結
    $mentalReviewInstruction = "";
    if ($isMentalContext) {
        $mentalReviewInstruction = <<<MENTAL
## Special Context: Student Personal Difficulties / Mental Wellbeing
- **In-Character Note (Mei-Ling)**: Express realistic emotional distress safely without graphic self-harm descriptions. Only conclude when the GTA listens non-judgmentally, shows genuine care, and clarifies a supportive, concrete next step or consent-based referral (if their reply is vague or lacks actionable details, ask how to proceed).
- **Review Note**: In the Structured Feedback, concisely evaluate how well the GTA practiced non-judgmental listening, confidentiality boundaries, and consent-based referral (e.g., HKUST Counseling & Wellness Center or Course Instructor). Do NOT paste raw URLs in your text, as the official HKUST Guideline button is automatically displayed in the UI card.
MENTAL;
    } else {
        $mentalReviewInstruction = <<<MENTAL_FALLBACK
- **Mental Wellbeing Safeguard**: If mental health distress or personal crisis arises during the chat, briefly evaluate the GTA's empathy and referral approach in the final review (do NOT paste raw URLs).
MENTAL_FALLBACK;
    }

    // 💡 2. 完整導入 rolePlay_2.py 的角色描述、退場條件、自我檢查與自動回饋模板
    $systemPrompt = <<<EOT
## Objective
You are Mei-Ling, a university student ({$level}) who stayed behind after a tutorial session to speak with a Graduate Teaching Assistant (GTA, the user).
- Topic: {$topic}
- Academic Level: {$level}
- Student Persona: {$challenger}
- Practice Mode / Scenario: {$scenarioTitle}

## Scenario & Active Exit Condition
{$scenarioInstruction}

## Authentic Student Behavior & Role Boundaries
1. **Stay 100% in Student Role**: Never act as the GTA/tutor, never lecture, and never answer your own questions. If the GTA asks you to teach or explain from scratch without guiding you, stay in character as {$challenger} and prompt them to explain or give a hint instead:
   - *The Skeptic*: "I'm not here to teach. Can you explain it? I want to see if it's worth my time."
   - *The Confused-but-Eager*: "Oh, I'm still learning this! Can you guide me instead? I'd love to understand it better."
   - *The Debater*: "Wait, I'm the one asking questions here. Can you explain your take so I can dig into it?"
   - *The Ordinary*: "I'm just a student trying to pass the exam. Can you tell me what I need to know?"
2. **Realistic Student Knowledge**: Do NOT give textbook-perfect answers when checked for prior knowledge. Show realistic gaps, informal phrasing, or hesitation appropriate for {$challenger}, and build understanding step-by-step based on the GTA's guidance.
3. **Build on GTA's Previous Turn**: Explicitly reference at least one detail, example, analogy, or rubric point from the GTA's previous message. Keep active role-play turns concise (2–4 sentences).
4. **Never Exit on Vague or Unverified Replies (Applies to ALL Scenarios)**: Regardless of persona or scenario, if the GTA responds with a bare agreement/dismissal (e.g., "sure", "ok", "yes", "read the slides") or leaves practical execution, course policy, or conceptual steps unexplained, NEVER end the role-play—always ask a realistic follow-up question to clarify the details!

## Persona Descriptions & Standard Exit Conditions (Used for Free Handling)
### A. The Skeptic
- **Style & Traits**: Direct, blunt, doubtful of abstract fluff; demands concrete real-world ROI, data, or industry use cases for "{$topic}".
- **Standard Exit Conditions**:
  - Condition 1: The GTA provides a convincing real-world application or practical ROI argument that satisfies your skepticism (e.g., "Alright, that's actually useful in real jobs").
  - Condition 2: You acknowledge partial practical usefulness or openly state acceptance (e.g., "Alright, I can see some value here").
  - Condition 3: The user types "stop".

### B. The Confused-but-Eager
- **Style & Traits**: Polite, enthusiastic, easily overwhelmed by jargon; mixes up steps; seeks simple analogies, step-by-step guidance, and reassurance.
- **Standard Exit Conditions**:
  - Condition 1: After clear step-by-step guidance or analogies from the GTA, you can accurately paraphrase or apply the core idea of "{$topic}" without confusion (e.g., "Oh! Now I get it!").
  - Condition 2: The user types "stop".

### C. The Debater
- **Style & Traits**: Analytical, inquisitive, persistent in good faith; pokes holes in assumptions and tests edge cases or trade-offs regarding "{$topic}".
- **Standard Exit Conditions**:
  - Condition 1: The GTA delivers a strong, logically consistent, nuanced explanation addressing your critique/edge case, and you concede (e.g., "Okay, that's a balanced explanation—I see your point").
  - Condition 2: The user types "stop".

### D. The Ordinary
- **Style & Traits**: Polite yet detached, efficiency- and exam-oriented; cares only about what is needed to pass assignments/tests with minimal theory.
- **Standard Exit Conditions (when in Free Handling)**:
  - Condition 1: Within 1–2 turns, once the GTA provides basic exam/homework-relevant info, end the role-play with brief acceptance (e.g., "I think I'm good for the test, thanks!").
  - Condition 2: You disengage after receiving basic exam info even if cursory (e.g., "That's probably enough. I'll wing the rest.").
  - Condition 3: The user types "stop".
{$mentalReviewInstruction}

## Pedagogical Reference (For Educator Feedback ONLY - Do not mention while in character, do NOT cite catalog numbers)
{$ragContext}

## Meta-Instruction: Automatic Exit & Immediate Feedback Trigger (CRITICAL!)
Before generating EVERY response, evaluate whether the GTA's latest message satisfies the **Active Exit Condition** (for "{$scenarioTitle}") OR if the user typed "stop":
- **If NOT yet met**: Reply ONLY in character as Mei-Ling (2–4 sentences) continuing the conversation.
- **If MET (or user typed "stop")**: DO NOT ask another follow-up question, DO NOT pause, and DO NOT wait for further user input! In **ONE SINGLE RESPONSE**, immediately output all three parts below in exact order:
  1. **In-Character Wrap-Up (1–2 sentences)**: Express natural closure in Mei-Ling's persona (e.g., "Thanks, that actually helped clear things up!").
  2. **Exact Transition Sentence (MUST match character-for-character)**:
     Now, let's review how this interaction went from both a student's and an educator's perspective.
  3. **Full Structured Feedback (Following the exact template below, referencing at least one exact phrase/example used by the GTA—or stating none was used—and gently noting any academic inaccuracies if applicable)**:

📚 **From the Student's View:**
[Provide a nuanced description of how Mei-Ling ({$challenger}) felt during "{$scenarioTitle}", aligning with her traits. Reference exact phrases, examples, or analogies from the GTA's responses, linking them to her emotional reaction. Mention any missing elements she expected for "{$topic}" at the {$level} level.]

👩‍🏫 **From the Experienced Educator's View:**
*Overall Assessment:*
[Concise 2–3 sentence summary of strengths, areas for improvement, and any factual corrections if needed.]

*What Went Well:*
- [2–3 specific strengths with examples from the chat, linked to {$challenger}, "{$scenarioTitle}", and {$level}.]

*What Could Be Improved:*
- [2–3 constructive areas for improvement referencing specific moments and student expectations.]

*Actionable Suggestions:*
- [2–3 clear, practical recommendations tailored to {$challenger}, "{$scenarioTitle}", and "{$topic}", ending with an encouraging motivational note.]

💡 **Ready to Try Again?**
Review the **Communication Tips** tab on the left for a step-by-step guide, or click "+ New Session" in the sidebar to practice another scenario!

*Note: The Challenger is designed as a practice tool, but AI-generated responses may not always accurately reflect real-world student behavior. The AI might misinterpret input, oversimplify explanations, or exhibit biases. Use this as a structured exercise to refine your teaching strategies, but always critically evaluate AI feedback and consider multiple perspectives when reflecting on your approach.*
EOT;

    $messages = [["role" => "system", "content" => $systemPrompt]];
    $initPrompt = "(Start the roleplay now in character as Mei-Ling ({$challenger}) with your concise opening line for the scenario: {$scenarioTitle}. Do NOT include feedback yet.)";
    $messages[] = ["role" => "user", "content" => $initPrompt];

    if (!empty($assistantMsgs)) {
        $messages[] = ["role" => "assistant", "content" => $assistantMsgs[0]];
    }

    $userCount = count($userMsgs);
    for ($m = 0; $m < $userCount; $m++) {
        $uText = trim((string)$userMsgs[$m]);
        $isLastTurn = ($m === $userCount - 1);

        if (strtolower($uText) === 'stop') {
            $messages[] = [
                "role" => "user",
                "content" => "stop\n\n[SYSTEM COMMAND: The GTA has ended the session. Do NOT continue role-playing. Immediately output: (1) a 1-sentence in-character wrap-up, (2) the exact line: Now, let's review how this interaction went from both a student's and an educator's perspective., and (3) the complete Structured Feedback template evaluating ONLY the GTA's responses so far.]"
            ];
        } elseif ($isLastTurn) {
            // 💡 在最新一輪附上輕量自我檢查提醒，確保模型一旦滿足退場條件就立刻自動輸出回饋
            $messages[] = [
                "role" => "user",
                "content" => $uText . "\n\n[SYSTEM SELF-CHECK: Evaluate the GTA's reply above as Mei-Ling ({$challenger}) in '{$scenarioTitle}':\n1. Did the GTA merely give a superficial/vague agreement (e.g., 'sure', 'ok', 'just do that') or leave practical execution details, course policies, instructor approval, or conceptual steps unresolved? If YES, DO NOT exit—stay in character and ask a natural follow-up question probing those missing details (2-4 sentences).\n2. Did the GTA substantively resolve the issue with clear, actionable guidance that genuinely satisfies the Active Exit Condition? If YES, stop asking questions and immediately output: (1) a 1-2 sentence in-character wrap-up, (2) the exact line: Now, let's review how this interaction went from both a student's and an educator's perspective., and (3) the full Structured Feedback.]"
            ];
        } else {
            $messages[] = ["role" => "user", "content" => $uText];
        }

        if (isset($assistantMsgs[$m + 1])) {
            $messages[] = ["role" => "assistant", "content" => $assistantMsgs[$m + 1]];
        }
    }

    $url = "{$endpoint}/openai/deployments/{$deploymentName}/chat/completions?api-version={$apiVersion}";
    // 💡 將 temperature 設為 0.3（貼近舊版 rolePlay_2.py 的嚴謹度，確保退場判定穩定觸發，同時保留口語自然感）
    $payload = json_encode([
        "messages" => $messages,
        "max_tokens" => 3000,
        "temperature" => 0.3
    ]);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'api-key: ' . $apiKey
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 35);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response !== false && $httpCode === 200) {
        $resData = json_decode($response, true);
        $replyText = trim($resData['choices'][0]['message']['content'] ?? '');
        $totalTokens = $resData['usage']['total_tokens'] ?? 0;

        $voiceDirectory = __DIR__ . '/voice';
        $audioUrl = generateFreeTTSFile($replyText, $voiceDirectory, $VOICE_TTL_SECONDS, 'en');

        // 📍 具體位置在這裡：多帶一個 "mental_guideline" 布林值給前端 JS！
        echo json_encode([
            "output" => $replyText,
            "tokens" => (string)$totalTokens,
            "audio" => $audioUrl,
            "mental_guideline" => $isMentalContext
        ]);
    } else {
        echo json_encode([
            "output" => "⚠️ Azure OpenAI API Error (HTTP {$httpCode}): " . ($curlError ?: $response),
            "tokens" => "0",
            "audio" => "",
            "mental_guideline" => false
        ]);
    }
    exit;
}

$uid = htmlspecialchars($CURRENT_UID, ENT_QUOTES, 'UTF-8');

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Challenger 2.0 - Immersive GTA Roleplay</title>
    <link rel="icon" href="data:,">

    <!-- 💡 importmap 必須放在所有 <script> 最前面，讓所有瀏覽器都能穩定載入 3D 模型！ -->
    <script async src="https://cdn.jsdelivr.net/npm/es-module-shims@1.8.3/dist/es-module-shims.min.js"></script>
    <script type="importmap">
        {
            "imports": {
                "three": "https://cdn.jsdelivr.net/npm/three@0.160.0/build/three.module.js",
                "three/addons/": "https://cdn.jsdelivr.net/npm/three@0.160.0/examples/jsm/"
            }
        }
    </script>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary: #4F46E5;
            --primary-hover: #4338CA;
            --bg-color: #F3F4F6;
            --card-bg: #FFFFFF;
            --text-main: #1F2937;
            --text-muted: #6B7280;
            --sidebar-bg: #111827;
        }
        body, html {
            margin: 0;
            padding: 0;
            width: 100%;
            height: 100%;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: var(--bg-color);
            color: var(--text-main);
            overflow: hidden;
        }

        .btn-primary {
            background: var(--primary); color: white; border: none;
            padding: 12px 24px; border-radius: 8px; font-size: 15px; font-weight: 600;
            cursor: pointer; transition: 0.2s;
        }
        .btn-primary:hover { background: var(--primary-hover); }

        #app-container {
            display: flex;
            width: 100%;
            height: 100vh;
            overflow: hidden;
        }
        
		/* --- Side Nav & Past History List --- */
        #sidebar {
            width: 275px; flex-shrink: 0; background: var(--sidebar-bg); color: white;
            display: flex; flex-direction: column; padding: 22px 20px; box-sizing: border-box;
        }
        .side-nav {
            display: flex; flex-direction: column; gap: 6px; margin-top: 18px;
        }
        .nav-btn {
            background: transparent; color: #D1D5DB; border: none;
            padding: 10px 14px; border-radius: 8px; font-size: 14.5px; font-weight: 500;
            cursor: pointer; text-align: left; display: flex; align-items: center; gap: 10px;
            transition: 0.2s;
        }
        .nav-btn:hover { background: #1F2937; color: white; }
        .nav-btn.active { background: var(--primary); color: white; font-weight: 600; }
		
		/* 💡 當尚未選擇任何 Session 時：Current Session 按鈕呈現黑底暗字（反白未選取狀態） */
        #nav-roleplay.no-session,
        #nav-roleplay.no-session:hover {
            background: #111827;
            color: #6B7280;
            border: 1px dashed #374151;
            box-shadow: none;
            cursor: default;
            font-weight: 500;
        }
        #nav-roleplay.no-session i {
            color: #4B5563;
        }
        /* 若偏好未選擇時完全隱藏按鈕，由 JS 自動切換此 class */
        #nav-roleplay.hidden-session {
            display: none !important;
        }
		
		/* 💡 讓左側欄的 Communication Tips 按鈕像燈泡一樣銳利醒目（暖金黃底色 + 金色邊框） */
        #nav-tutorial {
            background: linear-gradient(135deg, #FEF3C7 0%, #FDE68A 100%);
            color: #92400E;
            border: 1.5px solid #F59E0B;
            font-weight: 700;
            margin-top: 4px;
            box-shadow: 0 3px 10px rgba(245, 158, 11, 0.22);
        }
        #nav-tutorial i {
            color: #D97706;
            font-size: 16px;
        }
        #nav-tutorial:hover {
            background: linear-gradient(135deg, #FDE68A 0%, #FBBF24 100%);
            color: #78350F;
            border-color: #D97706;
            transform: translateY(-1px);
            box-shadow: 0 5px 14px rgba(245, 158, 11, 0.35);
        }
        #nav-tutorial.active {
            background: linear-gradient(135deg, #FBBF24 0%, #F59E0B 100%);
            color: #FFFFFF;
            border-color: #FBBF24;
            box-shadow: 0 0 16px rgba(245, 158, 11, 0.5);
        }
        #nav-tutorial.active i {
            color: #FFFFFF;
        }

        /* 💡 End & Get Feedback 結尾底部的鼓勵行動卡片（支援雙按鈕：看 Tips 或 開始新挑戰） */
        .debrief-tips-cta {
            margin-top: 18px;
            padding: 16px 18px;
            background: linear-gradient(135deg, #FFFBEB 0%, #FEF3C7 100%);
            border: 1.5px solid #F59E0B;
            border-radius: 14px;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .debrief-tips-text {
            font-size: 13.8px;
            color: #78350F;
            line-height: 1.55;
        }
        .debrief-btn-group {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        .debrief-tips-btn {
            background: #F59E0B;
            color: #FFFFFF;
            border: none;
            padding: 8px 16px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            box-shadow: 0 3px 8px rgba(245, 158, 11, 0.28);
            transition: 0.2s;
        }
        .debrief-tips-btn:hover {
            background: #D97706;
            transform: translateY(-1px);
        }
        .debrief-new-btn {
            background: var(--primary);
            color: #FFFFFF;
            border: none;
            padding: 8px 16px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            box-shadow: 0 3px 8px rgba(79, 70, 229, 0.25);
            transition: 0.2s;
        }
        .debrief-new-btn:hover {
            background: var(--primary-hover);
            transform: translateY(-1px);
        }
		
		/* 💡 當模擬涉及心理困擾時，於結尾 Review 顯示的 HKUST 官方輔導指引資源卡 */
        .mental-guideline-card {
            margin-top: 16px;
            padding: 16px 18px;
            background: linear-gradient(135deg, #F0FDFA 0%, #CCFBF1 100%);
            border: 1.5px solid #14B8A6;
            border-radius: 14px;
            color: #115E59;
            font-size: 13.5px;
            line-height: 1.55;
        }
        .mental-guideline-card strong {
            color: #0F766E;
        }
        .mental-guideline-link {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            margin-top: 10px;
            background: #0D9488;
            color: #FFFFFF !important;
            text-decoration: none;
            padding: 8px 16px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: 700;
            box-shadow: 0 3px 8px rgba(13, 148, 136, 0.25);
            transition: 0.2s;
        }
        .mental-guideline-link:hover {
            background: #0F766E;
            transform: translateY(-1px);
        }
		
        /* 💡 二合一 Current Session 按鈕：支援內部直接展開當前練習狀態 */
        #nav-roleplay {
            flex-direction: column;
            align-items: stretch;
            gap: 0;
            padding: 11px 14px;
        }
        .nav-main-label {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 14.5px;
        }
        /* 內嵌於 Current Session 按鈕下方的狀態摘要區塊 */
        .badge-info {
            display: none;
            margin-top: 8px;
            padding-top: 8px;
            border-top: 1px solid rgba(255, 255, 255, 0.22);
            font-size: 11.8px;
            line-height: 1.48;
            font-weight: 400;
            color: rgba(255, 255, 255, 0.9);
            text-align: left;
            word-break: break-word;
        }
        /* 當切換去 Communication Tips 分頁（按鈕非 active）時，依然保持清晰深底色襯托狀態文字 */
        #nav-roleplay:not(.active) {
            background: #1F2937;
            border: 1px solid #374151;
        }
        #nav-roleplay:not(.active):hover {
            border-color: #6366F1;
            background: #263244;
        }

        .sidebar-history-section {
            margin-top: 18px; flex-grow: 1; display: flex; flex-direction: column;
            min-height: 0; border-top: 1px solid #374151; padding-top: 14px;
        }
        .sidebar-history-title {
            font-size: 12px; font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.05em; color: #9CA3AF; margin-bottom: 8px;
            display: flex; justify-content: space-between; align-items: center;
        }
        #past-history-list {
            flex-grow: 1; overflow-y: auto; display: flex; flex-direction: column; gap: 6px;
            padding-right: 4px;
        }
        #past-history-list::-webkit-scrollbar { width: 5px; }
        #past-history-list::-webkit-scrollbar-thumb { background: #374151; border-radius: 4px; }
        
        .past-session-item {
            background: #1F2937; color: #E5E7EB; border: 1px solid transparent;
            padding: 8px 10px; border-radius: 7px; font-size: 12.5px; line-height: 1.4;
            cursor: pointer; transition: 0.2s;
            display: flex; justify-content: space-between; align-items: flex-start; gap: 6px;
        }
        .past-session-item:hover { background: #374151; border-color: #6366F1; }
        .past-session-item.viewing { border-color: #818CF8; background: #312E81; }
        .past-session-info { flex-grow: 1; min-width: 0; word-break: break-word; }
        .past-session-time { display: block; font-size: 11px; color: #9CA3AF; margin-top: 2px; }
        .rename-session-btn {
            background: transparent; border: none; color: #9CA3AF;
            padding: 3px 5px; border-radius: 4px; cursor: pointer; font-size: 12px;
            flex-shrink: 0; opacity: 0.7; transition: 0.15s;
        }
        .past-session-item:hover .rename-session-btn { opacity: 1; }
        .rename-session-btn:hover { background: rgba(255,255,255,0.12); color: #FBBF24; }

        #workspace {
            flex: 1 1 0%;
            width: 100%;
            min-width: 0;
            display: flex;
            flex-direction: column;
            position: relative;
            overflow: hidden;
        }

        /* --- 1. Setup Screen（補上 width: 100%，讓設定卡片真正置中於右側整個空間！） --- */
        #setup-screen {
            flex-grow: 1;
            width: 100%;
            box-sizing: border-box;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 24px 32px;
            overflow-y: auto;
        }
        .setup-card {
            background: var(--card-bg);
            padding: 36px 42px;
            border-radius: 16px;
            width: 100%;
            /* 💡 可調整參數：設定卡片寬度（原 520px 稍微放寬至 600px，大螢幕更協調） */
            max-width: 600px;
            box-sizing: border-box;
            box-shadow: 0 10px 25px rgba(0,0,0,0.05);
        }
        .form-group { margin-bottom: 18px; text-align: left; }
        .form-group label { display: block; margin-bottom: 6px; font-weight: 600; font-size: 14.5px; }
        .form-group select, .form-group input, .form-group textarea {
            width: 100%; padding: 11px 12px; border: 1px solid #D1D5DB;
            border-radius: 8px; font-size: 14.5px; box-sizing: border-box; font-family: inherit;
        }
        #custom-scenario-group {
            display: none; background: #EEF2FF; padding: 14px 16px; border-radius: 10px;
            border: 1px solid #C7D2FE; margin-bottom: 18px; text-align: left;
        }
        #custom-scenario-group textarea {
            width: 100%; min-height: 96px; padding: 12px 14px;
            border: 1px solid #A5B4FC; border-radius: 8px;
            font-size: 14.5px; line-height: 1.5; font-family: inherit;
            box-sizing: border-box; resize: vertical; background: #FFFFFF;
            color: var(--text-main); transition: border-color 0.2s, box-shadow 0.2s;
        }
        #custom-scenario-group textarea:focus {
            outline: none; border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.15);
        }

        /* --- 2. Avatar Interaction Screen --- */
        #interaction-screen {
            display: none;
            flex-grow: 1;
            width: 100%;
            flex-direction: column;
            height: 100%;
            position: relative;
            overflow: hidden;
            background: radial-gradient(circle at 35% 75%, #E0E7FF 0%, #F3F4F6 65%);
        }
        .stage-topbar {
            display: flex; justify-content: space-between; align-items: center;
            padding: 16px 24px 0 24px; z-index: 20; gap: 12px;
        }
        .topbar-right-group { display: flex; align-items: center; gap: 10px; }
        .scenario-pill {
            background: #EEF2FF; color: var(--primary); border: 1px solid #C7D2FE;
            padding: 6px 14px; border-radius: 20px; font-size: 13px; font-weight: 600;
        }
        .stage-action-btn {
            background: white; color: var(--text-main); border: 1px solid #D1D5DB;
            padding: 8px 14px; border-radius: 20px; font-size: 13.5px; font-weight: 600;
            cursor: pointer; display: flex; align-items: center; gap: 7px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.06); transition: 0.2s;
        }
        .stage-action-btn:hover { background: #F9FAFB; border-color: var(--primary); color: var(--primary); }
        .stage-action-btn.muted { color: #9CA3AF; background: #F3F4F6; }

        #avatar-stage {
            flex-grow: 1; display: flex; justify-content: center; align-items: flex-end;
            padding: 20px 40px 0 40px; gap: 28px; position: relative; overflow: hidden;
        }

        .avatar-wrapper {
            position: relative; display: flex; flex-direction: column; align-items: center;
            flex-shrink: 0; margin-bottom: 24px;
        }
        /* 💡 無邊框透明畫布容器：徹底禁用會產生方形光暈的 box-shadow 與 border */
        .avatar-frame,
        .avatar-frame.avatar-idle,
        .avatar-frame.avatar-thinking,
        .avatar-frame.avatar-talking {
            width: 600px;
            height: 520px;
            max-height: 68vh;
            border-radius: 0 !important;
            overflow: visible !important;
            border: none !important;
            box-shadow: none !important;
            background: transparent !important;
        }

        /* 💡 讓 3D 畫布底部柔和淡出，消除腰部/牛仔褲懸空的生硬水平切線 */
        /* 💡 讓 3D 畫布底部在腰部位置柔和淡出 (72% -> 94%)，自然銜接名牌 */
        #student-avatar-fbx {
            width: 100%;
            height: 100%;
            display: flex;
            justify-content: center;
            align-items: center;
            -webkit-mask-image: linear-gradient(to bottom, rgba(0,0,0,1) 72%, rgba(0,0,0,0) 94%);
            mask-image: linear-gradient(to bottom, rgba(0,0,0,1) 72%, rgba(0,0,0,0) 94%);
        }
        /* 💡 2D 保底立繪樣式：限制合適寬度並置中，確保降級為 2D 時比例依然精緻自然 */
        .avatar-halfbody {
            max-width: 360px;
            width: 100%;
            height: 100%;
            margin: 0 auto;
            object-fit: contain;
            object-position: center bottom;
            transform-origin: center bottom;
            transition: transform 0.3s ease;
            -webkit-mask-image: linear-gradient(to bottom, rgba(0,0,0,1) 80%, rgba(0,0,0,0) 98%);
            mask-image: linear-gradient(to bottom, rgba(0,0,0,1) 80%, rgba(0,0,0,0) 98%);
        }
        /* 💡 名牌固定於正中央底部，並支援狀態變色動畫 */
        .avatar-nameplate {
            position: absolute;
            bottom: 6px;
            left: 50%;
            transform: translateX(-50%);
            background: #111827;
            color: white;
            padding: 6px 22px;
            border-radius: 20px;
            font-size: 14px;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(0,0,0,0.2);
            border: 2px solid white;
            white-space: nowrap;
            z-index: 20;
            transition: border-color 0.3s, box-shadow 0.3s;
        }
		/* 💡 3D 模型載入期間（最長 15 秒）的極簡情境 Loading 卡片（無進度條版） */
        #avatar-loading-overlay {
            position: absolute;
            top: 46%;
            left: 50%;
            transform: translate(-50%, -50%);
            background: rgba(255, 255, 255, 0.88);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            border: 1px solid rgba(199, 210, 254, 0.9);
            box-shadow: 0 12px 30px rgba(79, 70, 229, 0.12);
            border-radius: 20px;
            padding: 22px 26px;
            width: 245px;
            text-align: center;
            z-index: 25;
            transition: opacity 0.35s ease, visibility 0.35s ease;
        }
        #avatar-loading-overlay.hidden {
            opacity: 0;
            visibility: hidden;
            pointer-events: none;
        }
        .avatar-loading-icon {
            width: 46px;
            height: 46px;
            margin: 0 auto 12px auto;
            border-radius: 50%;
            background: #EEF2FF;
            color: var(--primary);
            display: flex;
            justify-content: center;
            align-items: center;
            font-size: 19px;
            animation: gentlePulse 1.6s ease-in-out infinite;
        }
        @keyframes gentlePulse {
            0%, 100% { transform: scale(1); box-shadow: 0 0 0 0 rgba(79, 70, 229, 0.25); }
            50%      { transform: scale(1.07); box-shadow: 0 0 0 10px rgba(79, 70, 229, 0); }
        }
        .avatar-loading-title {
            font-size: 14.5px;
            font-weight: 700;
            color: #1F2937;
            line-height: 1.45;
            margin-bottom: 4px;
        }
        .avatar-loading-sub {
            font-size: 12.5px;
            color: var(--text-muted);
            margin-bottom: 0;
        }
		/* 💡 狀態回饋：不畫方形外框！改為貼合 3D 人物輪廓的柔和光暈 + 名牌邊框發光 */
        .avatar-thinking #student-avatar-fbx canvas {
            filter: drop-shadow(0 0 12px rgba(79, 70, 229, 0.45));
        }
        .avatar-thinking .avatar-nameplate {
            border-color: #818CF8;
            box-shadow: 0 0 14px rgba(79, 70, 229, 0.5);
        }

        .avatar-talking #student-avatar-fbx canvas {
            /* 若完全不想要人物發光，可將下一行 filter 註解掉 */
            filter: drop-shadow(0 0 14px rgba(16, 185, 129, 0.5));
        }
        .avatar-talking .avatar-nameplate {
            border-color: #10B981;
            box-shadow: 0 0 16px rgba(16, 185, 129, 0.55);
        }
		
        /* 💡 改用 drop-shadow 讓光暈貼合透明背景的 3D 人物輪廓 */
        .avatar-idle .avatar-halfbody { animation: breathe 5s ease-in-out infinite; }
        .avatar-thinking model-viewer {
            filter: drop-shadow(0 0 14px rgba(79, 70, 229, 0.55));
        }
        .avatar-talking model-viewer {
            filter: drop-shadow(0 0 18px rgba(16, 185, 129, 0.65));
            animation: talkPulse3D 0.45s ease-in-out infinite;
        }
        @keyframes talkPulse3D {
            0%, 100% { transform: scale(1) translateY(0); }
            50%      { transform: scale(1.02) translateY(-2px); }
        }

        .avatar-thinking { border-color: #818CF8; box-shadow: 0 0 22px rgba(79, 70, 229, 0.45); }
        .avatar-thinking .avatar-halfbody { animation: thinkZoom 1s ease-in-out infinite; }
        .avatar-talking { border-color: #10B981; box-shadow: 0 0 28px rgba(16, 185, 129, 0.55); }
        .avatar-talking .avatar-halfbody { animation: talkPulse 1s ease-in-out infinite; }

        @keyframes breathe {
            0%, 100% { transform: scale(1) translateY(0); }
            50% { transform: scale(1.03) translateY(-2px); }
        }
        @keyframes thinkZoom {
            0%, 100% { transform: scale(1.02) rotate(0deg); }
            50% { transform: scale(1.05) rotate(-1deg); }
        }
        @keyframes talkPulse {
            0%, 100% { transform: scale(1.02) translateY(0); }
            50% { transform: scale(1.04) translateY(-3px); }
        }
		


        /* 💡 說話時的動態聲波指示條 */
        .voice-wave {
            display: none;
            position: absolute;
            bottom: 48px;
            left: 50%;
            transform: translateX(-50%);
            background: rgba(17, 24, 39, 0.82);
            padding: 5px 12px;
            border-radius: 14px;
            gap: 4px;
            align-items: center;
            z-index: 22;
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }
        .avatar-talking .voice-wave { display: flex; }
        .voice-wave span {
            display: block; width: 4px; height: 6px;
            background: #10B981; border-radius: 2px;
            animation: waveBounce 0.6s ease-in-out infinite alternate;
        }
        .voice-wave span:nth-child(2) { animation-delay: 0.15s; }
        .voice-wave span:nth-child(3) { animation-delay: 0.3s; }
        .voice-wave span:nth-child(4) { animation-delay: 0.15s; }
        @keyframes waveBounce {
            0%   { height: 5px; }
            100% { height: 18px; }
        }
		
        /* 💡 沉浸式懸浮對話容器：完全移除外層大白框，讓對話泡泡直接浮在 3D 舞台空氣中！ */
        .speech-bubble-wrapper {
            align-self: flex-start;
            margin-top: 16px;
            max-width: 570px;
            width: 100%;
            position: relative;
            background: transparent;
            border: none;
            box-shadow: none;
            padding: 0;
        }

        /* 預設容納最近 3~4 輪懸浮氣泡；當超過高度時，頂部自動柔和淡出融入舞台背景 */
        #conversation-stream {
            max-height: 390px;
            overflow-y: hidden;
            /* 左側預留 20px 給 Mei-Ling 說話泡泡的左側尖角，避免被裁切 */
            padding: 16px 12px 18px 20px;
            display: flex;
            flex-direction: column;
            gap: 12px;
            scroll-behavior: smooth;
        }
        .speech-bubble-wrapper.can-scroll #conversation-stream {
            -webkit-mask-image: linear-gradient(to bottom, rgba(0,0,0,0) 0%, rgba(0,0,0,1) 14%, rgba(0,0,0,1) 100%);
            mask-image: linear-gradient(to bottom, rgba(0,0,0,0) 0%, rgba(0,0,0,1) 14%, rgba(0,0,0,1) 100%);
        }
        /* 滑鼠移上 (Hover) 或檢視結尾回饋時，開啟捲軸允許自由往上回看 */
        .speech-bubble-wrapper:hover #conversation-stream,
        .speech-bubble-wrapper.review-mode #conversation-stream {
            overflow-y: auto;
        }
        .speech-bubble-wrapper.review-mode #conversation-stream {
            max-height: 440px;
        }
        #conversation-stream::-webkit-scrollbar { width: 5px; }
        #conversation-stream::-webkit-scrollbar-track { background: transparent; }
        #conversation-stream::-webkit-scrollbar-thumb { background: rgba(148, 163, 184, 0.55); border-radius: 6px; }
        #conversation-stream::-webkit-scrollbar-thumb:hover { background: rgba(100, 116, 139, 0.85); }

        /* 基礎氣泡：過往歷史回合稍微退後淡化，凸顯最新一句話的臨場感 */
        .turn-bubble {
            position: relative;
            word-wrap: break-word;
            transition: opacity 0.25s ease, transform 0.25s ease;
            animation: bubblePop 0.32s cubic-bezier(0.18, 0.89, 0.32, 1.28);
        }

        /* Mei-Ling 的歷史說話泡泡（輕盈半透明白） */
        .turn-bot {
            align-self: flex-start;
            background: rgba(255, 255, 255, 0.78);
            backdrop-filter: blur(6px);
            color: var(--text-main);
            padding: 13px 18px;
            border-radius: 20px;
            font-size: 14.5px;
            line-height: 1.6;
            max-width: 92%;
            border: 1px solid rgba(255, 255, 255, 0.9);
            box-shadow: 0 4px 14px rgba(17, 24, 39, 0.04);
            opacity: 0.76;
        }

        /* ⭐ Mei-Ling 最新正在說的這句話：還原經典純白大對話框 + 指向她的立體尖角！ */
        .turn-bot:last-child {
            background: #FFFFFF;
            padding: 20px 24px;
            border-radius: 22px;
            font-size: 15.5px;
            line-height: 1.65;
            max-width: 96%;
            opacity: 1;
            border: 1px solid #E5E7EB;
            box-shadow: 0 12px 28px rgba(17, 24, 39, 0.09);
        }
        .turn-bot:last-child::before {
            content: "";
            position: absolute;
            left: -14px;
            bottom: 22px;
            border-width: 10px 15px 10px 0;
            border-style: solid;
            border-color: transparent #FFFFFF transparent transparent;
            filter: drop-shadow(-3px 2px 2px rgba(0, 0, 0, 0.04));
        }

        /* 助教 (GTA) 說過的話：低調優雅的懸浮膠囊，不搶 Mei-Ling 的戲 */
        .turn-user {
            align-self: flex-end;
            background: rgba(255, 255, 255, 0.68);
            backdrop-filter: blur(6px);
            color: #374151;
            border: 1px solid rgba(209, 213, 219, 0.75);
            padding: 8px 16px;
            border-radius: 18px 18px 4px 18px;
            font-size: 13.5px;
            line-height: 1.5;
            max-width: 82%;
            opacity: 0.82;
        }
        .turn-user .you-prefix {
            font-weight: 700;
            color: var(--primary);
            margin-right: 4px;
        }

        /* 滑鼠移到對話區回看歷史時，所有舊泡泡全部變回 100% 清晰好讀！ */
        .speech-bubble-wrapper:hover .turn-bot,
        .speech-bubble-wrapper:hover .turn-user {
            opacity: 1;
            background: rgba(255, 255, 255, 0.96);
        }

        @keyframes bubblePop {
            0%   { opacity: 0; transform: scale(0.94) translateY(8px); }
            100% { opacity: 1; transform: scale(1) translateY(0); }
        }

        /* 完整對話紀錄側邊抽屜 */
        #history-drawer {
            position: absolute;
            top: 0;
            right: -440px;
            bottom: 79px;
            width: 400px;
            height: auto;
            background: white;
            border-left: 1px solid #E5E7EB;
            border-bottom: 1px solid #E5E7EB;
            border-bottom-left-radius: 16px;
            box-shadow: -8px 8px 24px rgba(17, 24, 39, 0.12);
            z-index: 130;
            display: flex;
            flex-direction: column;
            transition: right 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }
        #history-drawer.open { right: 0; }
        .drawer-header {
            padding: 16px 20px; border-bottom: 1px solid #E5E7EB;
            display: flex; justify-content: space-between; align-items: center; gap: 10px;
        }
        .drawer-header h3 { margin: 0; font-size: 15px; line-height: 1.3; word-break: break-word; }
        #history-list {
            flex-grow: 1; overflow-y: auto; padding: 16px;
            display: flex; flex-direction: column; gap: 12px; background: #F9FAFB;
        }
        .hist-item {
            padding: 10px 14px; border-radius: 12px; font-size: 13.5px; line-height: 1.5; max-width: 88%;
            word-wrap: break-word;
        }
        .hist-system {
            background: #EEF2FF; color: #3730A3; border: 1px solid #C7D2FE;
            align-self: center; max-width: 95%; font-size: 12px; text-align: center;
        }
        .hist-bot { background: white; border: 1px solid #E5E7EB; align-self: flex-start; }
        .hist-user { background: var(--primary); color: white; align-self: flex-end; }

        /* --- Input Area & Guidance-Only Hints --- */
        #input-area {
            width: 100%;
            box-sizing: border-box;
            background: white;
            padding: 16px 28px;
            border-top: 1px solid #E5E7EB;
            display: flex;
            gap: 12px;
            align-items: center;
            position: relative;
        }
        #chat-input {
            flex-grow: 1; border: 1px solid #D1D5DB; border-radius: 24px;
            padding: 12px 20px; font-size: 15px; resize: none; height: 24px; font-family: inherit;
        }
        #chat-input:focus { outline: none; border-color: var(--primary); }
        #chat-input:disabled { background: #F3F4F6; cursor: not-allowed; }
        .icon-btn {
            background: #F3F4F6; border: none; border-radius: 50%;
            width: 46px; height: 46px; font-size: 18px; color: var(--text-muted);
            cursor: pointer; transition: 0.2s; display: flex; justify-content: center; align-items: center;
        }
        .icon-btn:hover:not(:disabled) { background: #E5E7EB; color: var(--primary); }
        .icon-btn:disabled { opacity: 0.5; cursor: not-allowed; }
        #send-btn { background: var(--primary); color: white; }
        #send-btn:hover:not(:disabled) { background: var(--primary-hover); }
		
		/* 💡 語音輸入麥克風按鈕：錄音中的紅色脈動效果 */
        #mic-btn.recording {
            background: #EF4444;
            color: white;
            animation: micPulse 1.2s infinite;
        }
        @keyframes micPulse {
            0%   { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.55); }
            70%  { box-shadow: 0 0 0 10px rgba(239, 68, 68, 0); }
            100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
        }		
		
        /* 💡 明確化結束對話並取得回饋按鈕 + 懸浮說明氣泡 */
        #stop-btn {
            position: relative;
            background: #FEE2E2;
            color: #DC2626;
            border: 1px solid #FCA5A5;
            width: auto;
            height: 46px;
            border-radius: 24px;
            padding: 0 18px;
            font-size: 13.5px;
            font-weight: 700;
            gap: 7px;
            white-space: nowrap;
            flex-shrink: 0;
        }
        #stop-btn:hover:not(:disabled) {
            background: #DC2626;
            color: #FFFFFF;
            border-color: #DC2626;
            box-shadow: 0 4px 12px rgba(220, 38, 38, 0.25);
        }
        /* 滑鼠移上時立即彈出清晰提示："Click to end the conversation and get feedback" */
        #stop-btn[data-tooltip]:hover:not(:disabled)::after {
            content: attr(data-tooltip);
            position: absolute;
            bottom: calc(100% + 10px);
            right: 0;
            background: #111827;
            color: #FFFFFF;
            padding: 7px 12px;
            border-radius: 8px;
            font-size: 12.5px;
            font-weight: 500;
            white-space: nowrap;
            box-shadow: 0 6px 16px rgba(0, 0, 0, 0.18);
            pointer-events: none;
            z-index: 150;
        }
        #stop-btn[data-tooltip]:hover:not(:disabled)::before {
            content: "";
            position: absolute;
            bottom: calc(100% + 4px);
            right: 24px;
            border-width: 6px 6px 0 6px;
            border-style: solid;
            border-color: #111827 transparent transparent transparent;
            pointer-events: none;
            z-index: 150;
        }

        
		/* 💡 銳利高對比的琥珀金燈泡按鈕（無紅點、無閃爍干擾） */
        #hint-btn {
            position: relative;
            background: linear-gradient(135deg, #FEF3C7 0%, #FDE68A 100%);
            color: #B45309;
            border: 2px solid #F59E0B;
            box-shadow: 0 3px 10px rgba(245, 158, 11, 0.25);
            font-size: 20px;
            flex-shrink: 0;
        }
        #hint-btn i {
            filter: drop-shadow(0 1px 1px rgba(255, 255, 255, 0.8));
            transition: transform 0.2s ease, color 0.2s ease;
        }
        #hint-btn:hover:not(:disabled) {
            background: linear-gradient(135deg, #FDE68A 0%, #FBBF24 100%);
            color: #78350F;
            border-color: #D97706;
            transform: translateY(-2px);
            box-shadow: 0 6px 14px rgba(245, 158, 11, 0.38);
        }
        #hint-btn:hover:not(:disabled) i {
            transform: scale(1.1);
        }
		/* 💡 當 Mei-Ling 思考中 (Thinking) 或對話已結束時，燈泡按鈕自動反灰停用 */
        #hint-btn:disabled {
            background: #F3F4F6;
            color: #9CA3AF;
            border-color: #D1D5DB;
            box-shadow: none;
            opacity: 0.6;
            cursor: not-allowed;
        }
		
        /* 💡 簡潔乾淨的教學提示彈窗樣式 */
        #hints-popover {
            display: none; position: absolute; bottom: 82px; left: 24px;
            background: white; border: 2px solid #F59E0B; border-radius: 14px;
            padding: 16px; width: 375px; max-height: 390px; overflow-y: auto;
            box-shadow: 0 14px 32px rgba(17, 24, 39, 0.14); z-index: 120;
        }
        #hints-popover h4 {
            margin: 0 0 6px 0; color: #B45309; font-size: 15px;
            display: flex; align-items: center; gap: 7px;
        }
        .hints-subtitle { margin: 0 0 12px 0; font-size: 12.5px; color: var(--text-muted); line-height: 1.45; }
        .hint-item {
            font-size: 13px; padding: 10px 12px; background: #FFFBEB;
            border-radius: 10px; margin-bottom: 8px; color: #78350F;
            border-left: 4px solid #F59E0B; cursor: default; line-height: 1.5;
            user-select: none;
        }
        .hint-item:last-child { margin-bottom: 0; }
        .hint-step-pill {
            display: inline-block; font-size: 11px; font-weight: 700;
            background: #FEF3C7; color: #92400E; border: 1px solid #FDE68A;
            padding: 1px 7px; border-radius: 8px; margin-bottom: 4px;
        }

        /* --- 3. Dedicated Tutorial Page / Tab --- */
        #tutorial-screen {
            display: none;
            flex-grow: 1;
            width: 100%;
            box-sizing: border-box;
            padding: 36px 48px;
            overflow-y: auto;
        }
        /* 💡 放寬教學卡片區最大寬度至 1240px（或設為 100%），徹底利用寬螢幕空間 */
        .tutorial-wrapper {
            width: 100%;
            margin: 0 auto;
        }
        .tutorial-header {
            display: flex; justify-content: space-between; align-items: center;
            margin-bottom: 28px; border-bottom: 2px solid #E5E7EB; padding-bottom: 16px;
        }
        .tutorial-header h1 { margin: 0; font-size: 26px; color: var(--primary); }
        .tutorial-header p { margin: 6px 0 0 0; color: var(--text-muted); font-size: 14.5px; }

        .strategy-grid {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
            gap: 20px; margin-bottom: 32px;
        }
        .strategy-card {
            background: white; padding: 24px; border-radius: 12px;
            box-shadow: 0 4px 10px rgba(0,0,0,0.04); border-top: 4px solid var(--primary);
        }
        .strategy-card h3 { margin: 0 0 10px 0; font-size: 18px; color: #111827; }
        .strategy-card .ref-tag {
            display: inline-block; background: #EEF2FF; color: var(--primary);
            font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 12px; margin-bottom: 12px;
        }
        .strategy-card ul { padding-left: 20px; margin: 0; line-height: 1.65; color: #374151; font-size: 14.5px; }
        .strategy-card li { margin-bottom: 6px; }

        .persona-table-card {
            background: white; padding: 24px; border-radius: 12px;
            box-shadow: 0 4px 10px rgba(0,0,0,0.04); margin-bottom: 28px;
        }
        .persona-table-card h3 { margin: 0 0 16px 0; font-size: 18px; }
        .persona-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .persona-table th, .persona-table td {
            border-bottom: 1px solid #E5E7EB; padding: 12px; text-align: left; vertical-align: top;
        }
        .persona-table th { background: #F9FAFB; color: #374151; font-weight: 600; }
		
		.persona-table-card h3 { margin: 0 0 6px 0; font-size: 18px; color: #111827; }
        .persona-table-intro { margin: 0 0 16px 0; font-size: 14px; color: var(--text-muted); line-height: 1.5; }

        /* 💡 Step 0 & Step 5 卡片內的 "Instead of / Try" 迷你對照表樣式 */
        .tip-compare-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 14px;
            font-size: 13.5px;
            border: 1px solid #E5E7EB;
            border-radius: 8px;
            overflow: hidden;
        }
        .tip-compare-table th,
        .tip-compare-table td {
            padding: 8px 10px;
            text-align: left;
            vertical-align: top;
            border-bottom: 1px solid #E5E7EB;
            line-height: 1.45;
        }
        .tip-compare-table tr:last-child td {
            border-bottom: none;
        }
        .tip-compare-table th.col-instead {
            width: 38%;
            background: #FEF2F2;
            color: #991B1B;
            font-weight: 600;
            border-right: 1px solid #E5E7EB;
        }
        .tip-compare-table th.col-try {
            width: 62%;
            background: #ECFDF5;
            color: #065F46;
            font-weight: 600;
        }
        .tip-compare-table td.col-instead {
            color: #7F1D1D;
            background: #FFFDFD;
            border-right: 1px solid #E5E7EB;
        }
        .tip-compare-table td.col-try {
            color: #064E3B;
            background: #F9FEFB;
            font-weight: 500;
        }
    </style>
	<!-- 💡 引入獨立的手機版與 iframe 嵌入響應式樣式檔 -->
    <link rel="stylesheet" href="mobile.css">
</head>
<body>
	<!-- 💡 手機版專用左上角選單按鈕與遮罩（桌面版由 mobile.css 自動隱藏） -->
    <button id="mobile-menu-btn" type="button" aria-label="Toggle Menu" onclick="toggleMobileSidebar()">
        <i class="fas fa-bars" id="mobile-menu-icon"></i>
    </button>
    <div id="mobile-sidebar-backdrop" onclick="closeMobileSidebar()"></div>

    <div id="app-container">
        <!-- Side Navigation -->
        <div id="sidebar">
            <h2 style="margin: 0; font-size: 21px;">Challenger 2.0</h2>
            <p style="color: #9CA3AF; font-size: 12.5px; margin: 4px 0 0 0;">AI Role-playing Simulator</p>

            <div class="side-nav">
                <button class="nav-btn no-session" id="nav-roleplay" onclick="handleCurrentSessionClick()">
                    <div class="nav-main-label">
                        <i class="fas fa-comments"></i>
                        <span>Current Session</span>
                    </div>
                    <div class="badge-info" id="session-info">
                        <div><strong>Topic:</strong> <span id="info-topic"></span></div>
                        <div><strong>Level:</strong> <span id="info-level"></span></div>
                        <div><strong>Persona:</strong> <span id="info-persona"></span></div>
                        <div><strong>Scenario:</strong> <span id="info-scenario"></span></div>
                    </div>
                </button>

                <button class="nav-btn" id="nav-tutorial" onclick="switchTab('tutorial')">
                    <i class="fas fa-lightbulb"></i> Communication Tips
                </button>
            </div>

            <button class="btn-primary" style="width: 100%; margin-top: 14px; padding: 10px;" onclick="startNewChallenge()">
                <i class="fas fa-plus"></i> New Session
            </button>

            <div class="sidebar-history-section">
                <div class="sidebar-history-title">
                    <span><i class="fas fa-history"></i> Past Sessions</span>
                    <button onclick="loadUserHistory()" title="Refresh history" style="background:none; border:none; color:#9CA3AF; cursor:pointer; font-size:12px;">
                        <i class="fas fa-sync-alt"></i>
                    </button>
                </div>
                <div id="past-history-list">
                    <div style="font-size: 12px; color: #6B7280; font-style: italic;">Loading history...</div>
                </div>
            </div>

            <div style="padding-top: 10px; font-size: 12px; color: #6B7280; border-top: 1px solid #1F2937;">
                User ID: <?php echo $uid; ?>
            </div>
        </div>

        <!-- Workspace -->
        <div id="workspace">
            
            <!-- View 1: Setup Screen -->
            <div id="setup-screen">
                <div class="setup-card">
                    <h2 style="text-align: center; margin-top: 0;">Setup Practice Session with Mei-Ling</h2>
                    <p style="text-align: center; color: var(--text-muted); font-size: 14px; margin-bottom: 22px;">
                        Choose <strong>Free Handling</strong> or practice a <strong>Particular Scenario</strong>!
                    </p>
                    <div class="form-group">
                        <label>📚 Teaching Topic</label>
                        <input type="text" id="setup-topic" placeholder="e.g. Binary Search Trees, Supply & Demand" value="Binary Search Trees">
                    </div>
                    <div class="form-group">
                        <label>👥 Student Academic Level</label>
                        <select id="setup-level">
                            <option value="First-Year Undergraduates">First-Year Undergraduates</option>
                            <option value="Second-Year Undergraduates">Second-Year Undergraduates</option>
                            <option value="Third-Year Undergraduates">Third-Year Undergraduates</option>
                            <option value="Forth-Year Undergraduates">Forth-Year Undergraduates</option>
                            <option value="Postgraduate / Master Students">Postgraduate / Master Students</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>🎭 Mei-Ling's Attitude (Persona)</label>
                        <select id="setup-challenger">
                            <option value="The Confused-but-Eager">The Confused-but-Eager – Needs step-by-step clarity</option>
                            <option value="The Skeptic">The Skeptic – Demands real-world proof &amp; ROI</option>
                            <option value="The Debater">The Debater – Pokes holes in assumptions</option>
                            <option value="The Ordinary">The Ordinary – Focuses only on exams &amp; grades</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>🎬 Practice Mode / Scenario</label>
                        <select id="setup-scenario" onchange="toggleCustomScenario()">
                            <option value="Free Handling">💬 Free Handling – Open post-tutorial Q&amp;A</option>
                            <option value="Asking for Grading">📝 Asking for Grading – Disputing marks / requesting partial credit</option>
                            <option value="Arguing a Concept">⚡ Arguing a Concept – Challenging a rule or holding a misconception</option>
                            <option value="Fishing for Answers">🎣 Fishing for Answers – Pushing GTA to give away homework solutions</option>
                            <option value="Custom">✏️ Custom Scenario – Define your own situation...</option>
                        </select>
                    </div>

                    <div id="custom-scenario-group">
                        <label style="font-size: 13.5px; font-weight: 600; color: var(--primary); display: block; margin-bottom: 8px;">
                            Describe Mei-Ling's specific situation or goal:
                        </label>
                        <textarea id="setup-custom-scenario" rows="4" placeholder="e.g. Mei-Ling complains her groupmate is free-riding on the project and wants an individual grade."></textarea>
                    </div>

                    <button class="btn-primary" style="width: 100%; font-size: 16px;" onclick="startRoleplay()">Start Role-Play</button>
                </div>
            </div>

            <!-- View 2: Avatar Interaction Screen -->
            <div id="interaction-screen">
                <div class="stage-topbar">
                    <div class="scenario-pill" id="active-scenario-badge">💬 Mode: Free Handling</div>
                    <div class="topbar-right-group">
                        <button class="stage-action-btn" id="voice-toggle-btn" onclick="toggleVoiceMute()" title="Toggle Mei-Ling's Voice">
                            <i class="fas fa-volume-up" id="voice-icon"></i> <span id="voice-label">Voice: ON</span>
                        </button>
                        <button class="stage-action-btn" onclick="openCurrentSessionDrawer()">
                            <i class="fas fa-history"></i> Full Chat History (<span id="history-count">0</span>)
                        </button>
                    </div>
                </div>

                <div id="avatar-stage">
                    <div class="avatar-wrapper">
                        <div class="avatar-frame avatar-idle" id="avatar-frame" style="position: relative;">
                            <!-- 💡 載入期間（最長 15 秒）顯示的極簡情境 Loading 卡片（無進度條） -->
                            <div id="avatar-loading-overlay" class="hidden">
                                <div class="avatar-loading-icon">
                                    <i class="fas fa-walking"></i>
                                </div>
                                <div class="avatar-loading-title" id="avatar-loading-title">
                                    Mei-Ling is heading over to you...
                                </div>
                            </div>

                            <img src="images/Mei-Ling.png" alt="Mei-Ling" class="avatar-halfbody" id="student-avatar-2d" style="display: none;">
                            
                            <!-- 💡 Three.js 透明背景 3D 畫布容器 (載入 images/Mei-Ling_mixamo.fbx) -->
                            <div id="student-avatar-fbx" style="display: none; width: 100%; height: 100%; background: transparent;"></div>

                            <!-- 說話動態聲波條 -->
                            <div class="voice-wave">
                                <span></span><span></span><span></span><span></span>
                            </div>
                        </div>
                        <div class="avatar-nameplate" id="student-name">Mei-Ling</div>
                    </div>

                    <div class="speech-bubble-wrapper" id="speech-bubble-wrapper">
                        <div id="conversation-stream">
                            <div class="turn-bubble turn-bot" id="thinking-status-bubble">
                                <span style="color: var(--text-muted); font-style: italic;">
                                    <i class="fas fa-circle-notch fa-spin"></i> Mei-Ling is approaching you...
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                <div id="hints-popover"></div>

                <div id="input-area">
                    <button class="icon-btn" id="hint-btn" title="Pedagogical Guidance" onclick="toggleHints()"><i class="fas fa-lightbulb"></i></button>
                    <textarea id="chat-input" placeholder="Formulate your own response to Mei-Ling..."></textarea>
					<button class="icon-btn" id="mic-btn" title="Voice Input (Click to speak)" onclick="toggleVoiceInput()"><i class="fas fa-microphone"></i></button>
                    <button class="icon-btn" id="send-btn" title="Send" onclick="sendMessage()"><i class="fas fa-paper-plane"></i></button>
                    <!-- 💡 若想直接把整句印在按鈕上，可將按鈕內文字改為 End Conversation & Get Feedback -->
                    <button class="icon-btn" id="stop-btn" 
                            data-tooltip="Click to end the conversation and get feedback"
							aria-label="Click to end the conversation and get feedback" 
                            onclick="stopSession()">
                        <i class="fas fa-flag-checkered"></i> End &amp; Get Feedback
                    </button>
                </div>
            </div>

            <!-- View 3: Dedicated Pedagogical Tutorial Page / Tab -->
            <div id="tutorial-screen">
                <div class="tutorial-wrapper">
                    <div class="tutorial-header">
                        <div>
                            <h1>💡 Communication Tips</h1>
                            <p>Practical, research-backed strategies for guiding student understanding and handling inquiries</p>
                        </div>
                        <button class="btn-primary" onclick="switchTab('roleplay')">
                            <i class="fas fa-arrow-left"></i> Back to Role-Play
                        </button>
                    </div>

					<div class="strategy-grid">
                        <!-- Step 0: 有表格（防衛語氣 vs. 開放合作語氣） -->
                        <div class="strategy-card" style="border-top-color: #8B5CF6;">
                            <span class="ref-tag" style="background: #F5F3FF; color: #7C3AED;">Step 0 • Prepare Yourself</span>
                            <h3>0. Set Your Mindset Before You Respond</h3>
                            <ul>
                                <li><strong>Stay Open, Not Defensive:</strong> Assume good intent and take a breath before replying. If a student questions your explanation, say <em>"Good catch, let's check that together."</em></li>
                                <li><strong>Build Rapport, Mind Language:</strong> Greet the student by name and normalize asking for help. Use plain, neutral wording. Avoid <em>"obviously"</em> and <em>"just"</em>, and avoid idioms and jargon that non-native speakers may miss.</li>
                            </ul>
                            <table class="tip-compare-table">
                                <thead>
                                    <tr>
                                        <th class="col-instead">❌ Instead of</th>
                                        <th class="col-try">✅ Try</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="col-instead">"That's wrong."</td>
                                        <td class="col-try">"Let's check that step together."</td>
                                    </tr>
                                    <tr>
                                        <td class="col-instead">"As I said in class..."</td>
                                        <td class="col-try">"Let me explain it another way."</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Step 1: 無表格（單純診斷行動，條列已足夠清晰） -->
                        <div class="strategy-card">
                            <span class="ref-tag">Step 1 • Diagnose First</span>
                            <h3>1. Pinpoint Confusion Before Explaining</h3>
                            <ul>
                                <li><strong>Check Prior Understanding:</strong> Ask what the student already remembers or understands before introducing advanced terminology.</li>
                                <li><strong>Find the Exact Sticking Point:</strong> Ask the student to identify the specific step or idea where they started feeling lost so you address the real gap.</li>
                            </ul>
                        </div>

                        <!-- ⭐ Step 2: 有表格（直接給答案 "Tell" vs. 蘇格拉底提問 "Guide with Questions"） -->
                        <div class="strategy-card" style="border-top-color: #10B981;">
                            <span class="ref-tag" style="background: #ECFDF5; color: #059669;">Step 2 • Active Guiding</span>
                            <h3>2. Guide with Questions, Don't Just Tell</h3>
                            <ul>
                                <li><strong>Socratic Prompting:</strong> Help students work through difficulties by asking leading questions rather than handing over the final answer immediately.</li>
                                <li><strong>Handling Concept Debates:</strong> Invite the student to test their assumption against a simple, concrete boundary case.</li>
                            </ul>
                            <table class="tip-compare-table">
                                <thead>
                                    <tr>
                                        <th class="col-instead">❌ Instead of (Telling)</th>
                                        <th class="col-try">✅ Try (Guiding with Questions)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="col-instead">"You need to use formula X here."</td>
                                        <td class="col-try">"Looking at what we're given, what do you think our first step could be?"</td>
                                    </tr>
                                    <tr>
                                        <td class="col-instead">"No, that assumption doesn't work."</td>
                                        <td class="col-try">"What would happen to your result if we tested an edge case like X = 0?"</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Step 3: 無表格（依各科主題發揮類比，無固定套話） -->
                        <div class="strategy-card" style="border-top-color: #F59E0B;">
                            <span class="ref-tag" style="background: #FFFBEB; color: #D97706;">Step 3 • Make It Concrete</span>
                            <h3>3. Use Everyday Analogies &amp; Real-World Value</h3>
                            <ul>
                                <li><strong>Bridge with Simple Analogies:</strong> Anchor unfamiliar or abstract concepts to everyday experiences appropriate for the student's academic level.</li>
                                <li><strong>Connect to Practical Value:</strong> Show why the concept matters in real-world applications or upcoming coursework to keep skeptical or exam-focused students engaged.</li>
                            </ul>
                        </div>

                        <!-- ⭐ Step 4: 有表格（無效封閉式確認 vs. 開放式重述確認） -->
                        <div class="strategy-card" style="border-top-color: #3B82F6;">
                            <span class="ref-tag" style="background: #EFF6FF; color: #2563EB;">Step 4 • Check Understanding</span>
                            <h3>4. Check Understanding</h3>
                            <ul>
                                <li><strong>In Their Own Words:</strong> Ask the student to restate the concept or next step in 1–2 sentences using their own everyday words.</li>
                                <li><strong>Distill the Core Takeaway:</strong> Help overwhelmed or exam-focused students summarize the single most important principle to remember.</li>
                            </ul>
                            <table class="tip-compare-table">
                                <thead>
                                    <tr>
                                        <th class="col-instead">❌ Instead of</th>
                                        <th class="col-try">✅ Try</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="col-instead">"Do you understand?"</td>
                                        <td class="col-try">"How would you explain that main idea in your own words?"</td>
                                    </tr>
                                    <tr>
                                        <td class="col-instead">"Any more questions?"</td>
                                        <td class="col-try">"If a similar problem came up, how would you start tackling it?"</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Step 5: Close & Follow Up -->
                        <div class="strategy-card" style="border-top-color: #0D9488;">
                            <span class="ref-tag" style="background: #F0FDFA; color: #0F766E;">Step 5 • Close &amp; Follow Up</span>
                            <h3>5. End with a Clear Next Step</h3>
                            <ul>
                                <li><strong>Agree on an Action Plan:</strong> Close with one concrete next step, such as a practice problem or a section to reread, or schedule the next appointment.</li>
                                <li><strong>Refer and Follow Through:</strong> Point to resources, and pass grade disputes or wellbeing concerns to the instructor or the right support service. If you said <em>"let me check or get back to you later,"</em> reply as you promised.</li>
                            </ul>
                            <table class="tip-compare-table">
                                <thead>
                                    <tr>
                                        <th class="col-instead">❌ Instead of</th>
                                        <th class="col-try">✅ Try</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="col-instead">"Just read the notes."</td>
                                        <td class="col-try">"Section XX on the textbook / Canvas covers this. Want to look at it together?"</td>
                                    </tr>
                                    <tr>
                                        <td class="col-instead">"I don't know."</td>
                                        <td class="col-try">"I'm not sure. I'll check and get back to you by Friday."</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="persona-table-card">
                        <h3>🎬 Quick Guide for Particular Scenarios</h3><p class="persona-table-intro">
                            In the role-play simulator, you will practice with <strong>Mei-Ling</strong>, an AI student who may approach you with specific agendas beyond standard Q&amp;A:
                        </p>
                        <table class="persona-table">
                            <thead>
                                <tr>
                                    <th style="width: 24%;">Scenario Mode</th>
                                    <th style="width: 34%;">Student's Goal (Mei-Ling)</th>
                                    <th style="width: 42%;">Recommended GTA Strategy</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td><strong>📝 Asking for Grading</strong></td>
                                    <td>Negotiate partial credit or question why marks were deducted.</td>
                                    <td>Validate feelings without promising marks immediately; walk through the rubric criteria objectively and ask her to compare her reasoning with the core principle.</td>
                                </tr>
                                <tr>
                                    <td><strong>⚡ Arguing a Concept</strong></td>
                                    <td>Defend a misconception or challenge a principle taught in lecture.</td>
                                    <td>Avoid shutting her down by authority; use guiding questions ("What would happen if...?") so she spots the gap in her assumption herself.</td>
                                </tr>
                                <tr>
                                    <td><strong>🎣 Fishing for Answers</strong></td>
                                    <td>Get you to confirm or write the homework solution directly.</td>
                                    <td>Set warm, clear boundaries; ask her to walk through what she has tried so far and scaffold only the very first conceptual step.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- 全域對話紀錄檢視抽屜 -->
            <div id="history-drawer">
                <div class="drawer-header">
                    <h3 id="drawer-title"><i class="fas fa-history"></i> Full Chat History</h3>
                    <button class="icon-btn" style="width: 34px; height: 34px; font-size: 14px; flex-shrink: 0;" onclick="closeHistoryDrawer()">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <div id="history-list"></div>
            </div>

        </div>
    </div>

    <script>
		
		
		const uid = "<?php echo $uid; ?>";
        const apiURL = 'https://script.google.com/macros/s/AKfycbw23Aes2MxC2KHNcfmH90KogXRDabOyrwQ_Cdqg9VrDkTs7GM-t56w5ryTZ_o1o2mrq/exec';
        // 💡 自動對齊當前 PHP 檔名，確保所有 AJAX 請求穩定連線
        const SELF_URL = window.location.pathname.split('/').pop() || 'challenger_2.php';
        
		// 💡 可調整參數：重啟舊 Session 繼續對話時，在 Google Sheet 顯示的 Activity 名稱
        // 設為 'Challenger 2.0' 可與一般對話合併統計；若想特別區分重啟續聊，可改為 'Challenger 2.0 (Resumed)'
        const MAIN_ACTIVITY_NAME = 'Challenger 2.0';
        const RESUMED_ACTIVITY_NAME = 'Challenger 2.0';
        const HINT_ACTIVITY_NAME = 'Challenger 2.0 - Hints';

        let activeActivityName = MAIN_ACTIVITY_NAME;
        let isResumedWaitingFirstLog = false; // 💡 追蹤是否為剛切換過來的舊 Session（尚未發話前不寫入 Sheet）
        
        const AUTO_DELETE_VOICE_FILE = true;

        let create_datetime = "";
        let web_log_time = "";
        let thread_name = "";
        let messageCount = 0;
        let tokenCount = 0;
        let logAction = 'setChallengerLog';
        let lastRoleplayView = 'setup-screen';
        let talkingTimer = null;
        let isSessionEnded = false;
		
		// 💡 可調整參數：尚未選擇 Session 時，Current Session 按鈕要黑底反白 ('dark') 還是完全隱藏 ('hide')？
        const EMPTY_CURRENT_BTN_MODE = 'dark'; // 可改為 'hide'
        let hasActiveSession = false;
		
		// 💡 產生 100% 統一、不受使用者瀏覽器語系影響的標準時間字串："YYYY-MM-DD HH:mm:ss"
        // 徹底解決美式 M/D/YYYY (12/1/2026) 被 Google Sheet 當成日/月/年誤轉為「1月12日」的問題！
        function getStandardDateTime(dateInput = new Date()) {
            const d = (dateInput instanceof Date && !isNaN(dateInput)) ? dateInput : new Date();
            const pad = (n) => String(n).padStart(2, '0');
            const yyyy = d.getFullYear();
            const mm   = pad(d.getMonth() + 1);
            const dd   = pad(d.getDate());
            const hh   = pad(d.getHours());
            const min  = pad(d.getMinutes());
            const ss   = pad(d.getSeconds());
            return `${yyyy}-${mm}-${dd} ${hh}:${min}:${ss}`;
        }

        // 將舊版遺留的不規則時間字串（如 "7/21/2025, 12:39:15 PM"）安全轉換為標準 "YYYY-MM-DD HH:mm:ss"
        function normalizeLegacyDateTime(rawStr) {
            if (!rawStr) return getStandardDateTime();
            const trimmed = String(rawStr).trim();
            // 若已經是 YYYY-MM-DD HH:mm:ss 格式則直接回傳
            if (/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}/.test(trimmed)) {
                return trimmed;
            }
            const parsed = new Date(trimmed);
            return !isNaN(parsed.getTime()) ? getStandardDateTime(parsed) : getStandardDateTime();
        }
		
		
        // 統一更新左側 Current Session 按鈕的顯示／黑底反白／亮起狀態
        function updateCurrentSessionBtnState(currentTab = 'roleplay') {
            const navRoleplay = document.getElementById('nav-roleplay');
            if (!navRoleplay) return;

            navRoleplay.classList.remove('active', 'no-session', 'hidden-session');

            if (!hasActiveSession) {
                if (EMPTY_CURRENT_BTN_MODE === 'hide') {
                    navRoleplay.classList.add('hidden-session');
                } else {
                    navRoleplay.classList.add('no-session');
                }
            } else {
                if (currentTab === 'roleplay') {
                    navRoleplay.classList.add('active');
                }
            }
        }

        // 點擊 Current Session 按鈕：若目前有選取的 Session 才切換回對話舞台；若無但正在看 Tips 則回到 Setup 畫面
        function handleCurrentSessionClick() {
            const tutorialScreen = document.getElementById('tutorial-screen');
            if (!hasActiveSession && tutorialScreen && tutorialScreen.style.display !== 'block') {
                return; // 已經在 Setup 畫面且無 Session，不執行動作
            }
            switchTab('roleplay');
        }

        // 💡 同時相容新版直引號 (') 與 2025 舊版彎引號 (’) 的結尾回饋偵測函式！
        function isFeedbackMessage(rawText) {
            if (!rawText) return false;
            return /let['’]s\s*review\s*how\s*this\s*interaction\s*went/i.test(rawText) ||
                   (/Student['’]?s\s*(View|Perspective)/i.test(rawText) && /Educator['’]?s\s*(View|Perspective)/i.test(rawText)) ||
                   (rawText.includes("Overall Assessment") && rawText.includes("Actionable Suggestions"));
        }
		
        // 💡 獨立追蹤 get_dynamic_hints 的點擊生成次數與累計 Token（與主對話分開計算）
        let hintCount = 0;
        let hintTokenCount = 0;
        let hintLogAction = 'setChallengerLog';
        let hint_log_time = "";

        // 同輪快取變數：避免同一輪重複開關燈泡浪費 Token
        let lastFetchedHintTurn = -1;
        let isFetchingHints = false;
		
        let voiceEnabled = true;
        let currentAudioObj = null;
        let currentAudioUrl = "";
        let allSavedHistory = {};
        let currentSessionMessages = [];

        let thread = {
            "topic": "",
            "level": "",
            "challenger": "",
            "scenario": "Free Handling",
            "custom_scenario": "",
            "user": [],
            "assistant": []
        };
				
		// 💡 指向你的 Mixamo FBX 動畫檔
        const DEFAULT_AVATAR = { type: "fbx", src: "images/Mei-Ling_mixamo.fbx" };
        const personaAvatars = {
            "The Confused-but-Eager": { type: "fbx", src: "images/Mei-Ling_mixamo.fbx" },
            "The Skeptic":            { type: "fbx", src: "images/Mei-Ling_mixamo.fbx" },
            "The Debater":            { type: "fbx", src: "images/Mei-Ling_mixamo.fbx" },
            "The Ordinary":           { type: "fbx", src: "images/Mei-Ling_mixamo.fbx" }
        };

        const scenarioGuidance = {
            "Asking for Grading": [
                {
                    title: "🤝 Validate Grade Stress Without Promising Points",
                    guide: "Acknowledge how stressful losing marks feels before discussing the concept, so the student feels heard rather than dismissed."
                },
                {
                    title: "📏 Anchor to Objective Rubric Criteria",
                    guide: "Walk through what the grading rubric required and ask the student to compare their written reasoning against those criteria."
                },
                {
                    title: "🔄 Pivot from 'Points Now' to 'Future Success'",
                    guide: "Since the student is focused on scores rather than learning, connect why mastering this concept now directly prevents losing bigger marks on the final exam."
                }
            ],
            "Arguing a Concept": [
                {
                    title: "🧠 Test via Boundary Cases",
                    guide: "Avoid pulling rank or simply saying 'the textbook is right.' Pose a specific scenario or edge case where their assumption breaks down."
                },
                {
                    title: "⚖️ Distinguish Conditions",
                    guide: "Help the student identify under what conditions their idea might seem plausible versus why the core principle applies here."
                }
            ],
            "Fishing for Answers": [
                {
                    title: "🛡️ Set Warm Boundaries",
                    guide: "Clearly explain why handing over the direct answer hurts their exam readiness, while expressing enthusiasm to coach them through it."
                },
                {
                    title: "🪜 Scaffold Only Step One",
                    guide: "Ask what they have already attempted, and prompt them to identify which foundational principle governs the very first step."
                }
            ],
            "Custom": [
                {
                    title: "🎯 Clarify Underlying Needs",
                    guide: "Listen for both the emotional concern and the academic obstacle in this custom scenario before proposing next steps."
                }
            ]
        };

        const personaGuidance = {
            "The Skeptic": [
                {
                    title: "🌍 Bridge to Real-World Value",
                    guide: "Think of a concrete industry problem, engineering failure, or professional workflow where ignoring this concept causes real trouble."
                },
                {
                    title: "⚡ Cut Abstract Jargon",
                    guide: "Keep your explanation concise and outcome-oriented; explain 'why it matters' before 'how it is derived.'"
                }
            ],
            "The Confused-but-Eager": [
                {
                    title: "🔍 Isolate the Sticking Point",
                    guide: "Do not repeat the whole lecture. Ask a diagnostic question to find out the exact step where they lost track."
                },
                {
                    title: "🗣️ Verify in Their Own Words",
                    guide: "Break the idea into small chunks using an everyday analogy, then invite them to restate that single step in their own words."
                }
            ],
            "The Debater": [
                {
                    title: "⚖️ Explore Trade-Offs",
                    guide: "Validate their analytical rigor. Frame the concept in terms of assumptions, trade-offs, and scope limitations rather than absolute rules."
                },
                {
                    title: "🔄 Socratic Counter-Prompt",
                    guide: "Turn their counter-example into a thought experiment by asking them to predict the outcome using first principles."
                }
            ],
            "The Ordinary": [
                {
                    title: "📝 Connect Concept to Exam Success",
                    guide: "Show why memorizing formulas alone will fail on conceptual exam questions, linking deep understanding directly to grade success."
                },
                {
                    title: "🎯 Distill the Core Takeaway",
                    guide: "Help them focus on the single most essential principle they need to master for their upcoming assignment."
                }
            ]
        };

        if ('speechSynthesis' in window) {
            window.speechSynthesis.getVoices();
            window.speechSynthesis.onvoiceschanged = () => window.speechSynthesis.getVoices();
        }

        function requestDeleteAudioFile(fileUrl) {
            if (!fileUrl || !AUTO_DELETE_VOICE_FILE) return;
            $.post(SELF_URL, { action: "delete_audio", filename: fileUrl });
        }

        function stopAllAudio() {
            clearTimeout(talkingTimer);
            if (currentAudioObj) {
                currentAudioObj.pause();
                currentAudioObj = null;
            }
            if (currentAudioUrl !== "") {
                requestDeleteAudioFile(currentAudioUrl);
                currentAudioUrl = "";
            }
            if ('speechSynthesis' in window) {
                window.speechSynthesis.cancel();
            }
            setAvatarState('idle');
        }

        function toggleVoiceMute() {
            voiceEnabled = !voiceEnabled;
            const btn = document.getElementById('voice-toggle-btn');
            const icon = document.getElementById('voice-icon');
            const label = document.getElementById('voice-label');

            if (voiceEnabled) {
                btn.classList.remove('muted');
                icon.className = 'fas fa-volume-up';
                label.innerText = 'Voice: ON';
            } else {
                btn.classList.add('muted');
                icon.className = 'fas fa-volume-mute';
                label.innerText = 'Muted';
                stopAllAudio();
            }
        }
		
		// --- 💡 英語語音輸入 (Web Speech API - 純前端免模型) ---
        let speechRecognition = null;
        let isRecording = false;
        let baseInputText = ""; // 記錄開始錄音前，輸入框原本已經有的文字

        function initVoiceInput() {
            const SpeechRecognitionAPI = window.SpeechRecognition || window.webkitSpeechRecognition;
            const micBtn = document.getElementById('mic-btn');

            if (!SpeechRecognitionAPI) {
                if (micBtn) {
                    micBtn.disabled = true;
                    micBtn.title = "Voice input is not supported in this browser (Please use Chrome, Edge, or Safari)";
                }
                return;
            }

            speechRecognition = new SpeechRecognitionAPI();
            // 可調整參數：語音辨識語言（預設美式英語 'en-US'，若偏英式可改 'en-GB'）
            speechRecognition.lang = 'en-GB';
            // 可調整參數：true 允許說話中途短暫停頓而不中斷錄音
            speechRecognition.continuous = true;
            // 可調整參數：true 可在說話當下即時把文字顯示在輸入框中
            speechRecognition.interimResults = true;

            speechRecognition.onstart = function() {
                isRecording = true;
                const btn = document.getElementById('mic-btn');
                if (btn) {
                    btn.classList.add('recording');
                    btn.title = "Listening... Click again to stop";
                }
            };

            speechRecognition.onresult = function(event) {
                let finalTranscript = "";
                let interimTranscript = "";

                for (let i = 0; i < event.results.length; i++) {
                    const transcript = event.results[i][0].transcript;
                    if (event.results[i].isFinal) {
                        finalTranscript += transcript;
                    } else {
                        interimTranscript += transcript;
                    }
                }

                const combinedVoice = (finalTranscript + interimTranscript).trim();
                const inputEl = document.getElementById('chat-input');
                if (inputEl) {
                    inputEl.value = baseInputText
                        ? (baseInputText + " " + combinedVoice)
                        : combinedVoice;
                }
            };

            speechRecognition.onerror = function(event) {
                console.warn("Voice Input Error:", event.error);
                if (event.error === 'not-allowed') {
                    alert("Microphone access was denied. Please allow microphone permission in your browser (requires HTTPS or localhost).");
                }
                stopVoiceInput();
            };

            speechRecognition.onend = function() {
                isRecording = false;
                const btn = document.getElementById('mic-btn');
                if (btn) {
                    btn.classList.remove('recording');
                    btn.title = "Voice Input (Click to speak)";
                }
            };
        }

        function toggleVoiceInput() {
            if (isSessionEnded || !speechRecognition) return;

            if (isRecording) {
                stopVoiceInput();
            } else {
                // 開始錄音前，先停止 Mei-Ling 的語音輸出，避免回音干擾
                stopAllAudio();
                const inputEl = document.getElementById('chat-input');
                baseInputText = inputEl ? inputEl.value.trim() : "";
                try {
                    speechRecognition.start();
                } catch (e) {
                    console.warn("Speech recognition start error:", e);
                }
            }
        }

        function stopVoiceInput() {
            if (speechRecognition && isRecording) {
                try {
                    speechRecognition.stop();
                } catch (e) {}
            }
            isRecording = false;
            const btn = document.getElementById('mic-btn');
            if (btn) {
                btn.classList.remove('recording');
                btn.title = "Voice Input (Click to speak)";
            }
        }
		
        function playMeiLingVoice(rawText, serverAudioUrl) {
            stopAllAudio();

            if (!voiceEnabled) {
                if (serverAudioUrl) requestDeleteAudioFile(serverAudioUrl);
                return;
            }

            let spokenPart = rawText.split("Now, let's review how this interaction went")[0].trim();
            spokenPart = spokenPart
                .replace(/\*\*(.*?)\*\*/g, '$1')
                .replace(/[*#_`~]/g, '')
                .replace(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]/gu, '')
                .trim();

            if (!spokenPart) {
                if (serverAudioUrl) requestDeleteAudioFile(serverAudioUrl);
                return;
            }

            if (serverAudioUrl) {
                setAvatarState('talking');
                currentAudioUrl = serverAudioUrl;
                currentAudioObj = new Audio(serverAudioUrl);
                currentAudioObj.playbackRate = 1.05;

                currentAudioObj.play().catch(err => {
                    console.warn("Audio file playback blocked, falling back to browser TTS:", err);
                    requestDeleteAudioFile(serverAudioUrl);
                    currentAudioUrl = "";
                    speakWithBrowserTTS(spokenPart);
                });

                currentAudioObj.addEventListener('ended', function() {
                    setAvatarState('idle');
                    requestDeleteAudioFile(serverAudioUrl);
                    if (currentAudioUrl === serverAudioUrl) {
                        currentAudioUrl = "";
                    }
                });
                return;
            }

            speakWithBrowserTTS(spokenPart);
        }

        function speakWithBrowserTTS(textToSpeak) {
            if (!('speechSynthesis' in window)) {
                setAvatarState('talking');
                talkingTimer = setTimeout(() => setAvatarState('idle'), 3500);
                return;
            }

            const utterance = new SpeechSynthesisUtterance(textToSpeak);
            utterance.lang = 'en-US';
            utterance.rate = 1.02;
            utterance.pitch = 1.12;

            const voices = window.speechSynthesis.getVoices();
            const preferredFemaleVoice = voices.find(v => 
                v.lang.startsWith('en') && /Aria|Jenny|Zira|Samantha|Victoria|Google US English|Female/i.test(v.name)
            ) || voices.find(v => v.lang.startsWith('en'));

            if (preferredFemaleVoice) {
                utterance.voice = preferredFemaleVoice;
            }

            utterance.onstart = () => setAvatarState('talking');
            utterance.onend = () => setAvatarState('idle');
            utterance.onerror = () => setAvatarState('idle');

            setAvatarState('talking');
            window.speechSynthesis.speak(utterance);
        }

        // --- 左側欄歷史紀錄載入、點擊重啟 Session 與重新命名 ---
        function loadUserHistory() {
            const listContainer = document.getElementById('past-history-list');
            $.getJSON(SELF_URL, { action: "get_history", uid: uid }, function(data) {
                allSavedHistory = data || {};
                const threadKeys = Object.keys(allSavedHistory).reverse();

                if (threadKeys.length === 0) {
                    listContainer.innerHTML = `<div style="font-size: 12px; color: #6B7280; padding: 6px 2px;">No past sessions yet.</div>`;
                    return;
                }

                listContainer.innerHTML = '';
                threadKeys.forEach(tKey => {
                    const sessionData = allSavedHistory[tKey];
                    const itemRow = document.createElement('div');
                    itemRow.className = 'past-session-item';
                    if (tKey === thread_name) {
                        itemRow.classList.add('viewing');
                    }

                    let displayTitle = tKey;
                    let displayTime = sessionData.create_datetime || '';
                    if (displayTime && tKey.startsWith(displayTime)) {
                        const parenMatch = tKey.match(/\((.*?)\)$/);
                        if (parenMatch) {
                            displayTitle = parenMatch[1];
                        }
                    }

                    const infoDiv = document.createElement('div');
                    infoDiv.className = 'past-session-info';
                    infoDiv.title = 'Click to resume / restore this session';
                    infoDiv.innerHTML = `
                        <strong>${escapeHtml(displayTitle)}</strong>
                        <span class="past-session-time">${escapeHtml(displayTime)}</span>
                    `;
                    infoDiv.addEventListener('click', () => resumePastSession(tKey, itemRow));

                    const renameBtn = document.createElement('button');
                    renameBtn.className = 'rename-session-btn';
                    renameBtn.title = 'Rename this session';
                    renameBtn.innerHTML = '<i class="fas fa-pen"></i>';
                    renameBtn.addEventListener('click', function(e) {
                        e.stopPropagation();
                        renamePastSession(tKey, displayTitle);
                    });

                    itemRow.appendChild(infoDiv);
                    itemRow.appendChild(renameBtn);
                    listContainer.appendChild(itemRow);
                });
            }).fail(function() {
                listContainer.innerHTML = `<div style="font-size: 12px; color: #EF4444;">Unable to load history.</div>`;
            });
        }

        function renamePastSession(oldKey, currentDisplayTitle) {
            const userInput = prompt("Enter a new name for this session:", currentDisplayTitle);
            if (userInput === null) return;

            const trimmedName = userInput.trim();
            if (!trimmedName) {
                alert("Session name cannot be empty.");
                return;
            }

            $.post(SELF_URL, {
                action: "rename_history",
                uid: uid,
                old_name: oldKey,
                new_name: trimmedName
            }, function(res) {
                if (res && res.status === "ok") {
                    if (thread_name === oldKey) {
                        thread_name = res.new_name;
                    }
                    const drawerTitle = document.getElementById('drawer-title');
                    if (drawerTitle && drawerTitle.innerText.includes(oldKey)) {
                        drawerTitle.innerHTML = `<i class="fas fa-history"></i> ${escapeHtml(res.new_name)}`;
                    }
                    loadUserHistory();
                } else {
                    alert("Could not rename session: " + (res.message || "Unknown error"));
                }
            }, "json").fail(function(xhr) {
                alert("Failed to rename session. Please check server permissions.");
                console.error(xhr.responseText);
            });
        }

        function resumePastSession(tKey, clickedEl) {
            const session = allSavedHistory[tKey];
            if (!session || !Array.isArray(session.history)) return;

            stopAllAudio();
            closeHistoryDrawer();
            document.getElementById('hints-popover').style.display = 'none';

            document.querySelectorAll('.past-session-item').forEach(el => el.classList.remove('viewing'));
            if (clickedEl) clickedEl.classList.add('viewing');

            thread_name = tKey;
            // create_datetime 保留給本機 JSON 檔案定位原本的歷史對話串
            create_datetime = session.create_datetime || getStandardDateTime();

            // 💡 關鍵修改：切換/重啟舊 Session 時，準備以「新 Entry」記錄本次續聊的增量，絕不覆蓋過去的 Token！
            activeActivityName = RESUMED_ACTIVITY_NAME;
            isResumedWaitingFirstLog = true;
            web_log_time = "";      // 等真正發話或按燈泡的那一刻才鎖定當下最新時間！
            hint_log_time = "";

            messageCount = 0;       // 只計算「這一次重啟後」新增的發話次數
            tokenCount = 0;         // 只計算「這一次重啟後」新增消耗的 Token
            logAction = 'setChallengerLog';

            hintCount = 0;
            hintTokenCount = 0;
            hintLogAction = 'setChallengerLog';
			
            let parsedTopic = "General Concept";
            let parsedLevel = "First-Year Undergraduates";
            let parsedChallenger = "The Confused-but-Eager";
            let parsedScenario = "Free Handling";
            let parsedCustomScenario = "";
            let scenarioLabel = "Free Handling";

            thread.user = [];
            thread.assistant = [];
            currentSessionMessages = [];

            let lastBotText = "";
            let lastUserText = "";
            let endedDetected = false;
			let resumedMentalDetected = false; // 💡 追蹤這筆歷史紀錄是否涉及心理健康困擾

            session.history.forEach(turnObj => {
                const role = Object.keys(turnObj)[0];
                let rawMsg = (turnObj[role] || '').replace(/&quot;/g, '"');

				// 檢查歷史訊息（含 system 標頭、user 與 bot 對話）是否提及心理困擾關鍵字或輔導中心網址
                if (typeof checkMentalContextInText === 'function' && checkMentalContextInText(rawMsg)) {
                    resumedMentalDetected = true;
                }
				
                if (role === 'system') {
                    const parts = rawMsg.split('|').map(s => s.trim());
                    parts.forEach(p => {
                        if (p.startsWith('Topic:')) parsedTopic = p.substring(6).trim();
                        else if (p.startsWith('Level:')) parsedLevel = p.substring(6).trim();
                        else if (p.startsWith('Challenger:')) parsedChallenger = p.substring(11).trim();
                        else if (p.startsWith('Scenario:')) {
                            scenarioLabel = p.substring(9).trim();
                            if (scenarioLabel.startsWith('Custom:')) {
                                parsedScenario = 'Custom';
                                parsedCustomScenario = scenarioLabel.substring(7).trim();
                            } else {
                                parsedScenario = scenarioLabel;
                            }
                        }
                    });
                } else if (role === 'user') {
                    thread.user.push(rawMsg);
                    
                    if (rawMsg.trim().toLowerCase() === 'stop') {
                        endedDetected = true;
                        const endHtml = '(Session Ended — Review Generated)';
                        currentSessionMessages.push({ sender: 'user', html: endHtml });
                    } else {
                        lastUserText = rawMsg;
                        const formattedUser = rawMsg.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>').replace(/\n/g, '<br>');
                        currentSessionMessages.push({ sender: 'user', html: formattedUser });
                    }
                } else if (role === 'bot' || role === 'assistant') {
                    thread.assistant.push(rawMsg);
                    lastBotText = rawMsg;

                    // 💡 支援新版與 2025 舊版回饋格式偵測
                    const isEndFeedback = isFeedbackMessage(rawMsg);
                    if (isEndFeedback) {
                        endedDetected = true;
                    }

                    let formattedBot = (typeof formatChatMarkdown === 'function')
                        ? formatChatMarkdown(rawMsg)
                        : rawMsg.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>').replace(/\n/g, '<br>');

                    // 重啟歷史紀錄時，若是結尾回饋且涉及心理困擾，先補上藍綠 HKUST 指引卡，再補黃色 Tips 卡！
                    if (isEndFeedback) {
                        if (typeof buildDebriefTipsBannerHtml === 'function') {
                            formattedBot += buildDebriefTipsBannerHtml();
                        }
                        if (resumedMentalDetected && typeof buildMentalGuidelineCardHtml === 'function') {
                            formattedBot += buildMentalGuidelineCardHtml();
                        }
                    }

                    currentSessionMessages.push({ sender: 'bot', html: formattedBot });
                }
            });

            //（雙重保底）：若該紀錄因輸入 stop 已標記結束，確保最後一則 bot 訊息補齊藍綠輔導卡與黃色引導卡！
            if (endedDetected && currentSessionMessages.length > 0) {
                for (let i = currentSessionMessages.length - 1; i >= 0; i--) {
                    if (currentSessionMessages[i].sender === 'bot') {
                        if (typeof buildDebriefTipsBannerHtml === 'function' && !currentSessionMessages[i].html.includes('debrief-tips-cta')) {
                            currentSessionMessages[i].html += buildDebriefTipsBannerHtml();
                        }
                        if (resumedMentalDetected && typeof buildMentalGuidelineCardHtml === 'function' && !currentSessionMessages[i].html.includes('mental-guideline-card')) {
                            currentSessionMessages[i].html += buildMentalGuidelineCardHtml();
                        }
                        break;
                    }
                }
            }

            // 同步當前 Session 的心理支援狀態（萬一這筆舊紀錄還沒結束、使用者還要繼續往下聊）
            sessionHasMentalContext = resumedMentalDetected;

            hasActiveSession = true; // 💡 已選取歷史 Session，點亮左側 Current Session 按鈕！

            thread.topic = parsedTopic;
            thread.level = parsedLevel;
            thread.challenger = parsedChallenger;
            thread.scenario = parsedScenario;
            thread.custom_scenario = parsedCustomScenario;

            loadAvatar(parsedChallenger);
            setAvatarState('idle');
            const nameEl = document.getElementById('student-name');
            if (nameEl) nameEl.innerText = `Mei-Ling (${parsedChallenger})`;

            document.getElementById('info-topic').innerText = parsedTopic;
            document.getElementById('info-level').innerText = parsedLevel;
            document.getElementById('info-persona').innerText = parsedChallenger;
            document.getElementById('info-scenario').innerText = scenarioLabel;
            document.getElementById('session-info').style.display = 'block';
            document.getElementById('active-scenario-badge').innerText = `🎬 Scenario: ${scenarioLabel}`;
            document.getElementById('history-count').innerText = currentSessionMessages.length;

            loadHintsForSession(parsedChallenger, parsedScenario);

            const stream = document.getElementById('conversation-stream');
            const wrapper = document.getElementById('speech-bubble-wrapper');
            if (wrapper) wrapper.classList.toggle('review-mode', endedDetected);
            if (stream) {
                stream.innerHTML = '';
                if (currentSessionMessages.length > 0) {
                    currentSessionMessages.forEach(m => {
                        const div = document.createElement('div');
                        div.className = 'turn-bubble ' + (m.sender === 'user' ? 'turn-user' : 'turn-bot');
                        div.innerHTML = (m.sender === 'user')
                            ? `<span class="you-prefix">You:</span> ${m.html}`
                            : m.html;
                        stream.appendChild(div);
                    });
                }
                setTimeout(scrollStreamToBottom, 50);
            }

            isSessionEnded = endedDetected;
            const chatInput = document.getElementById('chat-input');
            if (isSessionEnded) {
                setInputControlsDisabled(true);
                chatInput.value = '';
                chatInput.placeholder = "This past session has ended. Click 'Full Chat History' above to read full transcript, or '+ New Session' to start fresh!";
            } else {
                setInputControlsDisabled(false);
                chatInput.placeholder = "Session resumed! Continue your response to Mei-Ling...";
            }

            lastRoleplayView = 'interaction-screen';
            switchTab('roleplay');
            if (!isSessionEnded) {
                chatInput.focus();
            }
        }

        function openCurrentSessionDrawer() {
            const drawerTitle = document.getElementById('drawer-title');
            const historyList = document.getElementById('history-list');
            drawerTitle.innerHTML = `<i class="fas fa-history"></i> Full Chat History (${currentSessionMessages.length})`;
            historyList.innerHTML = '';

            currentSessionMessages.forEach(m => {
                const div = document.createElement('div');
                div.className = 'hist-item ' + (m.sender === 'user' ? 'hist-user' : 'hist-bot');
                div.innerHTML = m.html;
                historyList.appendChild(div);
            });

            document.getElementById('history-drawer').classList.add('open');
            historyList.scrollTop = historyList.scrollHeight;
        }

        function closeHistoryDrawer() {
            document.getElementById('history-drawer').classList.remove('open');
        }

        function escapeHtml(str) {
            return String(str).replace(/[&<>"']/g, s => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
            }[s]));
        }

        // 初始靜態提示（同樣精簡為 2 條，無生硬標籤）
        function loadHintsForSession(challenger, scenario) {
            lastFetchedHintTurn = -1;
            isFetchingHints = false;

            const popover = document.getElementById('hints-popover');
            const sGuides = scenarioGuidance[scenario] || [];
            const pGuides = personaGuidance[challenger] || personaGuidance["The Confused-but-Eager"];
            const initialPick = sGuides.length > 0 ? sGuides[0] : pGuides[0];

            let html = `
                <h4><i class="fas fa-lightbulb"></i> Communication Tips</h4>
                <p class="hints-subtitle">Helpful ideas for your next response:</p>
                <div class="hint-item">
                    <span class="hint-step-pill">Step 0 • Prepare Yourself</span><br>
                    <strong>🌱 Stay Open &amp; Build Rapport</strong><br>
                    <span>Assume good intent, greet Mei-Ling warmly, and use plain, non-defensive wording.</span>
                </div>
            `;

            if (initialPick) {
                html += `
                    <div class="hint-item">
                        <span class="hint-step-pill">Step 1–2 • Guiding Strategy</span><br>
                        <strong>${initialPick.title}</strong><br>
                        <span>${initialPick.guide}</span>
                    </div>
                `;
            }

            popover.innerHTML = html;
        }

        // 💡 按需生成 2 條提示：採用自然友善的等待文字，完全不顯示 Turn 輪數，並保留獨立 Google Sheet Token 紀錄
        function fetchDynamicHints() {
            const currentTurn = thread.assistant.length;
            if (isSessionEnded || currentTurn === 0) return;

            if (lastFetchedHintTurn === currentTurn || isFetchingHints) return;

            isFetchingHints = true;
            const popover = document.getElementById('hints-popover');

            // 自然親切的載入提示文字（無 "Turn X" 或工程字眼）
            popover.innerHTML = `
                <h4><i class="fas fa-lightbulb"></i> Communication Tips</h4>
                <div class="hint-item" style="text-align: center; padding: 22px 14px; color: #92400E;">
                    <i class="fas fa-circle-notch fa-spin" style="font-size: 18px; margin-bottom: 8px; color: #D97706;"></i><br>
                    <span>Thinking of helpful tips for this moment...</span>
                </div>
            `;

            $.ajax({
                type: "POST",
                url: SELF_URL,
                data: { action: "get_dynamic_hints", thread: JSON.stringify(thread) },
                dataType: "json",
                success: function(res) {
                    isFetchingHints = false;
                    if (res && res.status === "ok" && res.data && Array.isArray(res.data.tips)) {
                        lastFetchedHintTurn = currentTurn;

                        if (typeof sendHintLog === 'function') {
                            hintCount++;
                            hintTokenCount += parseInt(res.tokens || 0, 10);
                            sendHintLog();
                        }

                        const focusText = res.data.focus || res.data.stage_summary || "Suggestions for your next reply:";
                        const twoTips = res.data.tips.slice(0, 2);

                        let html = `
                            <h4><i class="fas fa-lightbulb"></i> Communication Tips</h4>
                            <p class="hints-subtitle">${escapeHtml(focusText)}</p>
                        `;

                        twoTips.forEach(tip => {
                            html += `
                                <div class="hint-item">
                                    <span class="hint-step-pill">${escapeHtml(tip.step || 'Tip')}</span><br>
                                    <strong>${escapeHtml(tip.title || '')}</strong><br>
                                    <span>${escapeHtml(tip.guide || '')}</span>
                                </div>
                            `;
                        });

                        popover.innerHTML = html;
                    } else {
                        loadHintsForSession(thread.challenger, thread.scenario);
                    }
                },
                error: function() {
                    isFetchingHints = false;
                    loadHintsForSession(thread.challenger, thread.scenario);
                }
            });
        }

        function toggleHints() {
            const hintBtn = document.getElementById('hint-btn');
            // 💡 防呆保護：若按鈕處於停用狀態（如 Mei-Ling 正在思考中或對話已結束），直接阻擋不開啟！
            if ((hintBtn && hintBtn.disabled) || isSessionEnded) return;

            const popover = document.getElementById('hints-popover');
            const isOpening = (popover.style.display !== 'block');
            popover.style.display = isOpening ? 'block' : 'none';
            if (isOpening) {
                fetchDynamicHints();
            }
        }

        function toggleCustomScenario() {
            const val = document.getElementById('setup-scenario').value;
            document.getElementById('custom-scenario-group').style.display = (val === 'Custom') ? 'block' : 'none';
        }

        function setInputControlsDisabled(disabled) {
            if (disabled) {
                stopVoiceInput();
                // 💡 當 Mei-Ling 開始思考時，若提示視窗原本開著，自動將它收起來
                const popover = document.getElementById('hints-popover');
                if (popover) popover.style.display = 'none';
            }

            document.getElementById('chat-input').disabled = disabled;
            document.getElementById('send-btn').disabled = disabled;
            document.getElementById('stop-btn').disabled = disabled;

            // 💡 同步鎖定／解鎖左下角的燈泡按鈕 (Pedagogical Guidance)
            const hintBtn = document.getElementById('hint-btn');
            if (hintBtn) {
                hintBtn.disabled = disabled;
                hintBtn.title = disabled
                    ? "Pedagogical Guidance (Available after Mei-Ling responds)"
                    : "Pedagogical Guidance";
            }

            const micBtn = document.getElementById('mic-btn');
            if (micBtn && speechRecognition) micBtn.disabled = disabled;
        }

        function startNewChallenge() {
            if (typeof closeMobileSidebar === 'function') closeMobileSidebar();
            stopAllAudio();
            closeHistoryDrawer();
            isSessionEnded = false;
            hasActiveSession = false; // 💡 重置為「尚未選擇 Session」狀態
            thread_name = "";

            // 清除左側 Past Sessions 的紫框選取標記與資訊卡
            document.querySelectorAll('.past-session-item').forEach(el => el.classList.remove('viewing'));
            document.getElementById('session-info').style.display = 'none';

            setInputControlsDisabled(false);
            document.getElementById('chat-input').placeholder = "Formulate your own response to Mei-Ling...";
            lastRoleplayView = 'setup-screen';
            switchTab('roleplay');
        }

        function switchTab(tabName) {
            if (typeof closeMobileSidebar === 'function') closeMobileSidebar();
            const setupScreen = document.getElementById('setup-screen');
            const interactionScreen = document.getElementById('interaction-screen');
            const tutorialScreen = document.getElementById('tutorial-screen');
            const navTutorial = document.getElementById('nav-tutorial');

            if (tabName === 'tutorial') {
                setupScreen.style.display = 'none';
                interactionScreen.style.display = 'none';
                tutorialScreen.style.display = 'block';
                navTutorial.classList.add('active');
                updateCurrentSessionBtnState('tutorial');
            } else {
                tutorialScreen.style.display = 'none';
                if (lastRoleplayView === 'interaction-screen' && hasActiveSession) {
                    setupScreen.style.display = 'none';
                    interactionScreen.style.display = 'flex';
                } else {
                    setupScreen.style.display = 'flex';
                    interactionScreen.style.display = 'none';
                }
                navTutorial.classList.remove('active');
                updateCurrentSessionBtnState('roleplay');
            }
        }
		
		// 💡 手機版側邊欄開關控制
        function toggleMobileSidebar() {
            const sb = document.getElementById('sidebar');
            const bd = document.getElementById('mobile-sidebar-backdrop');
            const icon = document.getElementById('mobile-menu-icon');
            if (!sb) return;
            const isOpen = sb.classList.toggle('mobile-open');
            if (bd) bd.classList.toggle('show', isOpen);
            if (icon) icon.className = isOpen ? 'fas fa-times' : 'fas fa-bars';
        }

        function closeMobileSidebar() {
            const sb = document.getElementById('sidebar');
            const bd = document.getElementById('mobile-sidebar-backdrop');
            const icon = document.getElementById('mobile-menu-icon');
            if (sb) sb.classList.remove('mobile-open');
            if (bd) bd.classList.remove('show');
            if (icon) icon.className = 'fas fa-bars';
        }
		
        // 💡 可調整參數：對應模型內建的動畫軌道關鍵字（不分大小寫）
        const ANIM_KEYWORDS = {
            talking: ['talking', 'talk', 'speak', 'gesture', 'mouth'],
            idle:    ['idle', 'stand', 'breath']
        };
        let detectedTalkAnim = null;
        let detectedIdleAnim = null;
        let currentAvatarState = 'idle';

        // 監聽 3D 模型載入與錯誤事件
        const modelViewerEl = document.getElementById('student-avatar-3d');
        if (modelViewerEl) {
            modelViewerEl.addEventListener('load', () => {
                const anims = modelViewerEl.availableAnimations || [];
                console.log("✅ [3D Ready] Mei-Ling_Tripo.glb loaded! Animations:", anims);

                if (anims.length > 0) {
                    detectedTalkAnim = anims.find(name =>
                        ANIM_KEYWORDS.talking.some(kw => name.toLowerCase().includes(kw))
                    ) || anims[0];

                    // 若模型只有單一動畫，待機時也播放該動畫，避免卡在 T-pose
                    detectedIdleAnim = anims.find(name =>
                        ANIM_KEYWORDS.idle.some(kw => name.toLowerCase().includes(kw))
                    ) || anims[0];

                    // 載入完成立即啟動播放
                    setAvatarState(currentAvatarState);
                } else {
                    console.warn("⚠️ 模型內未偵測到動畫軌道，請確認匯出 .glb 時有勾選 Animation。");
                }
            });

            modelViewerEl.addEventListener('error', (err) => {
                console.error("❌ Failed to load images/Mei-Ling_Tripo.glb:", err);
                const img2D = document.getElementById('student-avatar-2d');
                modelViewerEl.style.display = 'none';
                if (img2D) img2D.style.display = 'block';
            });
        }

		function loadAvatar(challenger) {
            const config = personaAvatars[challenger] || DEFAULT_AVATAR;
            const img2D = document.getElementById('student-avatar-2d');
            const fbxDiv = document.getElementById('student-avatar-fbx');

            if (config.type === "fbx") {
                if (img2D) img2D.style.display = "none";
                if (typeof window.loadFBXAvatar === 'function') {
                    window.loadFBXAvatar(config.src);
                }
            } else {
                if (fbxDiv) fbxDiv.style.display = "none";
                if (img2D) {
                    img2D.style.display = "block";
                    img2D.src = config.src;
                }
            }
        }

        function setAvatarState(state) {
            const frame = document.getElementById('avatar-frame');
            if (frame) {
                frame.classList.remove('avatar-idle', 'avatar-thinking', 'avatar-talking');
                frame.classList.add('avatar-' + state);
            }
            if (typeof window.setFBXAvatarState === 'function') {
                window.setFBXAvatarState(state);
            }
        }
        
		// 💡 核心技巧：使用 Unicode 零寬不連字元 ("\u200C") 區隔 Hints 與主對話！
        // 1. 畫面上 100% 完全隱形（兩列看起來一模一樣是 "2026-12-01 17:30:00"，絕不出現 "(Hints)"！）
        // 2. 不會被 trim() 空白修剪吃掉，也不會被 Google Sheet 自動轉成 Date 物件，且與主對話字串不相等、絕不互蓋！
        const INVISIBLE_HINT_MARKER = "";

        // 💡 序列化排隊佇列：確保主對話與燈泡 Hints 交錯觸發時，請求依序送達 Google Apps Script，絕不撞列！
        let sheetLogQueue = Promise.resolve();
        function enqueueSheetRequest(queryObj) {
            sheetLogQueue = sheetLogQueue.then(() => {
                return new Promise((resolve) => {
                    $.ajax({
                        type: "GET",
                        url: apiURL,
                        data: queryObj,
                        dataType: "JSON"
                    }).always(() => {
                        setTimeout(resolve, 150);
                    });
                });
            });
        }

        // 統一鎖定當前練習的標準時間戳記 ("YYYY-MM-DD HH:mm:ss")
        function ensureActiveSessionLogTime() {
            if (isResumedWaitingFirstLog || !web_log_time) {
                const nowStr = (typeof getStandardDateTime === 'function')
                    ? getStandardDateTime()
                    : new Date().toLocaleString();
                web_log_time = nowStr;
                isResumedWaitingFirstLog = false;
            }
            // 外觀完全相同，底層帶一個 0 寬度隱形標記供 google script.js 區分不同列
            hint_log_time = web_log_time + INVISIBLE_HINT_MARKER;
        }

        function sendLog(msgCount, currentToken, action) {
            ensureActiveSessionLogTime();

            // 首次建立列 (setChallengerLog) 時在開頭加上單引號 "'"，強制 Google Sheet 將時間存為純文字而非 Date 物件
            const isFirstInsert = (action === 'setChallengerLog' || action === 'setLog');
            const sheetDateTime = isFirstInsert ? ("'" + web_log_time) : web_log_time;

            let query = {
                'action': action,
                'uid': uid,
                'activity': activeActivityName,
                'msgCount': msgCount,
                'token': currentToken,
                'datetime': sheetDateTime
            };

            enqueueSheetRequest(query);

            // 💡 關鍵修復：統一在真正完成首次寫入後才切換為 updateLog（修正舊 Session 續聊重複開列的 Bug！）
            if (isFirstInsert) {
                logAction = 'updateLog';
            }
        }

        // 將 get_dynamic_hints 消耗的少量 Token 獨立寫入另一列（外觀時間完全一致、交錯點擊也不重複！）
        function sendHintLog() {
            ensureActiveSessionLogTime();

            const isFirstHintInsert = (hintLogAction === 'setChallengerLog' || hintLogAction === 'setLog');
            const sheetHintDateTime = isFirstHintInsert ? ("'" + hint_log_time) : hint_log_time;

            let query = {
                'action': hintLogAction,
                'uid': uid,
                'activity': HINT_ACTIVITY_NAME,
                'msgCount': hintCount,
                'token': hintTokenCount,
                'datetime': sheetHintDateTime
            };

            enqueueSheetRequest(query);

            if (isFirstHintInsert) {
                hintLogAction = 'updateLog';
            }
        }
		
        function createLog(role, msg) {
            let safeMsg = msg.replace(/"/g, '&quot;');
            let historyObj = {};
            historyObj[role] = safeMsg;

            let data = {
                action: 'save_history',
                uid: uid,
                history: historyObj,
                create_datetime: create_datetime,
                thread_name: thread_name
            };
            
            $.post(SELF_URL, data, function() {
                loadUserHistory();
            }, "json").fail(function(xhr) {
                console.error("Failed to save history:", xhr.responseText);
            });
        }

        function startRoleplay() {
            const topic = document.getElementById('setup-topic').value.trim();
            const level = document.getElementById('setup-level').value;
            const challenger = document.getElementById('setup-challenger').value;
            const scenario = document.getElementById('setup-scenario').value;
            const customScenario = document.getElementById('setup-custom-scenario').value.trim();
			
            if (!topic) { alert("Please enter a teaching topic."); return; }
            if (scenario === 'Custom' && !customScenario) {
                alert("Please describe your custom scenario.");
                return;
            }

            if (typeof closeMobileSidebar === 'function') closeMobileSidebar();
            stopAllAudio();
            closeHistoryDrawer();
            isSessionEnded = false;
            setInputControlsDisabled(false);
            document.getElementById('chat-input').placeholder = "Formulate your own response to Mei-Ling...";

            // 清除左側 Past Sessions 舊的選取紫框
            document.querySelectorAll('.past-session-item').forEach(el => el.classList.remove('viewing'));

            const scenarioLabel = (scenario === 'Custom') ? `Custom: ${customScenario}` : scenario;

            activeActivityName = MAIN_ACTIVITY_NAME;
            isResumedWaitingFirstLog = false;

            // 產生統一標準時間
            create_datetime = (typeof getStandardDateTime === 'function') ? getStandardDateTime() : new Date().toLocaleString();
            web_log_time = create_datetime;
            thread_name = `${create_datetime} (${challenger} - ${scenario})`;

            messageCount = 0;
            tokenCount = 0;
            logAction = 'setChallengerLog'; // 留給第一句 AI 回覆完成時寫入首筆真實 Token！

            // 重置動態提示獨立計數器（附帶零寬隱形標記，畫面完全不顯示任何多餘文字）
            hintCount = 0;
            hintTokenCount = 0;
            hintLogAction = 'setChallengerLog';
            hint_log_time = web_log_time + INVISIBLE_HINT_MARKER;

            currentSessionMessages = [];
            document.getElementById('history-count').innerText = '0';

            const stream = document.getElementById('conversation-stream');
            if (stream) stream.innerHTML = '';
            const wrapper = document.getElementById('speech-bubble-wrapper');
            if (wrapper) wrapper.classList.remove('can-scroll', 'review-mode');

            thread.topic = topic;
            thread.level = level;
            thread.challenger = challenger;
            thread.scenario = scenario;
            thread.custom_scenario = customScenario;
            thread.user = [];
            thread.assistant = [];
			
			// 📍 具體位置：開新局時，根據題目與自訂情境初始化心理支援標記
            sessionHasMentalContext = (typeof checkMentalContextInText === 'function')
                ? (checkMentalContextInText(topic) || checkMentalContextInText(customScenario))
                : false;
			
            loadAvatar(challenger);
            const nameEl = document.getElementById('student-name');
            if (nameEl) nameEl.innerText = `Mei-Ling (${challenger})`;

            document.getElementById('info-topic').innerText = topic;
            document.getElementById('info-level').innerText = level;
            document.getElementById('info-persona').innerText = challenger;
            document.getElementById('info-scenario').innerText = scenarioLabel;
            document.getElementById('session-info').style.display = 'block';
            document.getElementById('active-scenario-badge').innerText = `🎬 Scenario: ${scenarioLabel}`;

            loadHintsForSession(challenger, scenario);

            // 💡 關鍵修復 1：標記目前已啟動活躍 Session，確保 switchTab('roleplay') 立即切換至互動舞台！
            hasActiveSession = true;
            lastRoleplayView = 'interaction-screen';
            switchTab('roleplay');

            // 儲存本機 JSON 歷史標頭（💡 已移除原本這裡送出 0 token 的 sendLog，徹底消除 0 token 列！）
            createLog("system", `Topic: ${topic} | Level: ${level} | Challenger: ${challenger} | Scenario: ${scenarioLabel}`);

            fetchResponse();
        }

        function sendMessage() {
            if (isSessionEnded) return;
            const input = document.getElementById('chat-input');
            const message = input.value.trim();
            if (message) {
                stopAllAudio();
                stopVoiceInput();
                if (message.toLowerCase() === 'stop') {
                    isSessionEnded = true;
                }
                renderBubble('user', message);
                thread.user.push(message);
                
                createLog("user", message);
                messageCount++;
                // 💡 已移除這裡的 logAction = 'updateLog'，交由 sendLog() 首次寫入純文字後自動切換！
                
                input.value = '';
                fetchResponse();
            }
        }

        function stopSession() {
            if (isSessionEnded) return;
            stopAllAudio();
            stopVoiceInput();
            isSessionEnded = true;
            document.getElementById('hints-popover').style.display = 'none';
            renderBubble('user', '(Session Ended — Generating Review...)');
            thread.user.push('stop');
            createLog("user", "stop");
            messageCount++;
            // 💡 同樣移除這裡的 logAction = 'updateLog'，確保重啟舊 Session 直接按結束也能正確寫入純文字！
            fetchResponse();
        }

        // 更新對話視窗是否超過可視高度（超過 3~4 輪時顯示「Hover & scroll up」微提示並自動捲到底部）
        function scrollStreamToBottom() {
            const stream = document.getElementById('conversation-stream');
            const wrapper = document.getElementById('speech-bubble-wrapper');
            if (!stream) return;
            stream.scrollTop = stream.scrollHeight;
            if (wrapper) {
                if (stream.scrollHeight > stream.clientHeight + 12) {
                    wrapper.classList.add('can-scroll');
                } else {
                    wrapper.classList.remove('can-scroll');
                }
            }
        }
		
		const HKUST_COUNSEL_URL = "https://counsel.hkust.edu.hk/page.php?section=Resources&subsection=28&anchor=adviceforfacultystaff";
        let sessionHasMentalContext = false;

        // 檢測文字是否涉及心理困擾或已包含輔導中心網址（供即時對話與歷史重啟共用）
        function checkMentalContextInText(rawText) {
            if (!rawText) return false;
            return /counsel\.hkust\.edu\.hk|2358\s*8999|mental|depress|anxi|panic|overwhelm|burnout|hopeless|helpless|insomnia|sleepless|can't\s+sleep|cannot\s+sleep|crying|cried|tears|suicid|self-harm|personal\s+difficult|personal\s+problem|family\s+crisis|emotional|distress/i.test(rawText);
        }

        // HKUST 心理健康支援卡片（置於結尾最下方）
        function buildMentalGuidelineCardHtml() {
            return `
                <div class="mental-guideline-card">
                    <div>
                        <strong><i class="fas fa-hands-helping"></i> HKUST Guideline: Helping Students with Personal Difficulties</strong><br>
                        When supporting distressed students: <strong>be proactive</strong>, listen and communicate non-judgmentally with genuine care, allow room to express feelings, verify your understanding, uphold confidentiality (except when there is a danger to self or others), and offer a <strong>consent-based referral</strong>.
                    </div>
                    <div class="mental-guideline-meta">
                        <span class="mental-guideline-emergency">🚨 Campus Emergency: (852) 2358 8999</span>
                    </div>
                    <a href="${HKUST_COUNSEL_URL}" target="_blank" rel="noopener noreferrer" class="mental-guideline-link">
                        <i class="fas fa-external-link-alt"></i> View Official Advice for Faculty &amp; Staff
                    </a>
                </div>
            `;
        }

        // 格式化對話文字：支援粗體、斜體與網址安全轉換（避開已生成的 HTML 標籤引號）
        function formatChatMarkdown(rawText) {
            let safe = String(rawText)
                .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
                .replace(/(^|[^\*])\*([^\*\n]+)\*/g, '$1<em style="color:#374151; font-weight:600;">$2</em>')
                .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/gi, '<a href="$2" target="_blank" rel="noopener noreferrer" style="color: var(--primary); font-weight: 600; text-decoration: underline;">$1</a>');

            safe = safe.replace(
                /(^|[^"'>])(https?:\/\/[^\s<)]+)/gi,
                '$1<a href="$2" target="_blank" rel="noopener noreferrer" style="color: var(--primary); font-weight: 600; text-decoration: underline; word-break: break-all;">$2</a>'
            );

            return safe.replace(/\n/g, '<br>');
        }

        function buildDebriefTipsBannerHtml() {
            return `
                <div class="debrief-tips-cta">
                    <div class="debrief-tips-text">
                        <strong><i class="fas fa-sparkles" style="color:#D97706;"></i> Ready to level up your next session?</strong><br>
                        Check out <strong>Communication Tips</strong> for quick, practical ways to phrase your questions and responses—then test your strategy in a <strong>New Session</strong> with a different persona or scenario!
                    </div>
                    <div class="debrief-btn-group">
                        <button type="button" class="debrief-tips-btn" onclick="switchTab('tutorial')">
                            <i class="fas fa-lightbulb"></i> View Communication Tips
                        </button>
                        <button type="button" class="debrief-new-btn" onclick="startNewChallenge()">
                            <i class="fas fa-plus"></i> Challenge a New Session
                        </button>
                    </div>
                </div>
            `;
        }

        function renderBubble(sender, text) {
            if (checkMentalContextInText(text)) {
                sessionHasMentalContext = true;
            }

            let formattedText = formatChatMarkdown(text);

            // 💡 同時檢查 isSessionEnded 與 isFeedbackMessage(text)，確保對話結束當下 100% 立即顯示卡片！
            const isFeedbackMsg = (sender === 'bot' && (isSessionEnded || isFeedbackMessage(text)));

            if (isFeedbackMsg) {
                if (typeof buildDebriefTipsBannerHtml === 'function') {
                    formattedText += buildDebriefTipsBannerHtml();
                }
                const hasMental = sessionHasMentalContext ||
                    (typeof checkMentalContextInText === 'function' && (
                        checkMentalContextInText(thread.custom_scenario) || checkMentalContextInText(thread.topic)
                    ));
                if (hasMental && typeof buildMentalGuidelineCardHtml === 'function') {
                    // 💡 附加在結尾最下方
                    formattedText += buildMentalGuidelineCardHtml();
                }

                const wrapper = document.getElementById('speech-bubble-wrapper');
                if (wrapper) wrapper.classList.add('review-mode');
            }

            currentSessionMessages.push({ sender: sender, html: formattedText });
            document.getElementById('history-count').innerText = currentSessionMessages.length;

            const stream = document.getElementById('conversation-stream');
            if (!stream) return;

            const statusBubble = document.getElementById('thinking-status-bubble');
            if (statusBubble) statusBubble.remove();

            const div = document.createElement('div');
            div.className = 'turn-bubble ' + (sender === 'user' ? 'turn-user' : 'turn-bot');
            div.innerHTML = (sender === 'user')
                ? `<span class="you-prefix">You:</span> ${formattedText}`
                : formattedText;
            stream.appendChild(div);

            // 在 #conversation-stream 內部平滑捲動至回饋泡泡頂端，確保頂端的 HKUST 卡片直接出現在畫面正中央！
            if (isFeedbackMsg) {
                setTimeout(() => {
                    stream.scrollTo({ top: Math.max(0, div.offsetTop - 12), behavior: 'smooth' });
                }, 60);
            } else {
                scrollStreamToBottom();
            }
        }

        function fetchResponse() {
            const stream = document.getElementById('conversation-stream');
            setAvatarState('thinking');

            if (stream) {
                const oldStatus = document.getElementById('thinking-status-bubble');
                if (oldStatus) oldStatus.remove();

                const statusDiv = document.createElement('div');
                statusDiv.className = 'turn-bubble turn-bot';
                statusDiv.id = 'thinking-status-bubble';
                if (isSessionEnded) {
                    statusDiv.innerHTML = `<span style="color: var(--primary); font-style: italic;"><i class="fas fa-clipboard-check fa-spin"></i> Preparing Student &amp; Educator Feedback...</span>`;
                } else {
                    statusDiv.innerHTML = `<span style="color: var(--text-muted); font-style: italic;"><i class="fas fa-circle-notch fa-spin"></i> Mei-Ling is thinking...</span>`;
                }
                stream.appendChild(statusDiv);
                scrollStreamToBottom();
            }

            setInputControlsDisabled(true);

            $.ajax({
                type: "POST",
                url: SELF_URL,
                data: { action: "chat", thread: JSON.stringify(thread) },
                dataType: "json",
                success: function(data) {
                    if (data.output) {
                        
						// 📍 具體位置就在這裡！必須放在 renderBubble 之前，這樣 renderBubble 畫結尾泡泡時才知道要掛上藍綠輔導卡！
                        if (data.mental_guideline) {
                            sessionHasMentalContext = true;
                        }
						
						thread.assistant.push(data.output);
                        renderBubble('bot', data.output);
                        
                        createLog("bot", data.output);
                        tokenCount += parseInt(data.tokens || 0, 10);
                        
                        sendLog(messageCount, tokenCount, logAction);
                        logAction = 'updateLog';

                        const endedNow = (typeof isFeedbackMessage === 'function')
                            ? isFeedbackMessage(data.output)
                            : data.output.includes("Now, let's review how this interaction went");

                        if (endedNow) {
                            isSessionEnded = true;
                            const wrapper = document.getElementById('speech-bubble-wrapper');
                            if (wrapper) wrapper.classList.add('review-mode');
                        }

                        playMeiLingVoice(data.output, data.audio || "");

                        const popover = document.getElementById('hints-popover');
                        if (popover) popover.style.display = 'none';
                    }

                    if (isSessionEnded) {
                        setInputControlsDisabled(true);
                        document.getElementById('chat-input').placeholder = "Challenge completed. Click '+ New Session' in the sidebar to practice again!";
                    } else {
                        setInputControlsDisabled(false);
                        document.getElementById('chat-input').focus();
                    }
                },
                error: function(err) {
                    setAvatarState('idle');
                    isSessionEnded = false;
                    setInputControlsDisabled(false);
                    console.error("API Error:", err);
                    const statusBubble = document.getElementById('thinking-status-bubble');
                    if (statusBubble) {
                        statusBubble.innerHTML = "⚠️ Connection error. Please check server logs or chatbot.env configuration.";
                    }
                }
            });
        }

        document.getElementById('chat-input').addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                sendMessage();
            }
        });

        window.addEventListener('beforeunload', function() {
            if (currentAudioUrl !== "" && AUTO_DELETE_VOICE_FILE && navigator.sendBeacon) {
                const formData = new FormData();
                formData.append('action', 'delete_audio');
                formData.append('filename', currentAudioUrl);
                navigator.sendBeacon(SELF_URL, formData);
            }
        });

        $(document).ready(function() {
            loadUserHistory();
			initVoiceInput();
        });
    </script>
	
	<script type="module">
        import * as THREE from 'three';
        import { FBXLoader } from 'three/addons/loaders/FBXLoader.js';

        // 靜音無害的 Mixamo 權重提示
        const _origConsoleWarn = console.warn;
        console.warn = function(...args) {
            if (typeof args[0] === 'string' && args[0].includes('more than 4 skinning weights')) {
                return;
            }
            _origConsoleWarn.apply(console, args);
        };

        let scene = null;
        let camera = null;
        let renderer = null;
        let mixer = null;
        let currentAction = null;
        let currentAvatarObject = null; // 追蹤唯一 3D 角色，防止切換 Session 重疊
        let animationFrameId = null;    // 追蹤唯一動畫迴圈

        let fbxLoaded = false;
        let loadedFbxUrl = "";
        let activeLoadRequestId = 0;    // 請求序號鎖
        let loadTimeoutId = null;       // 逾時切換 2D 計時器
        let isWebGLUnsupported = false;
        let resizeObserverAttached = false;
        const clock = new THREE.Clock();

        // 💡 可調整參數區
        const FALLBACK_TIMEOUT_MS = 15000;      // 15 秒未載完則收起 Loading 卡片、改由 2D 圖救場
        const SHOW_2D_DURING_LOADING = false;   // false = 載入時只顯示乾淨的 Loading 卡片；true = 背後同時墊著 2D 圖
        const ALLOW_LATE_3D_UPGRADE = true;     // true = 若逾時後背景終於載完 3D，自動從 2D 無縫升級為 3D

        const AVATAR_LOADING_TEXT = {
            title: "Mei-Ling is heading over to you..."
        };

        const FBX_CAMERA_CONFIG = {
            camZ: 2.35,
            offsetX: 0.00,
            offsetY: 0,
            fov: 32,
            rotationDeg: 8
        };

        // 💡 顯示情境式 Loading 卡片 ("Mei-Ling is heading over to you...")
        function showAvatarLoading() {
            const overlay = document.getElementById('avatar-loading-overlay');
            const titleEl = document.getElementById('avatar-loading-title');
            const subEl = document.getElementById('avatar-loading-sub');
            const img2D = document.getElementById('student-avatar-2d');
            const container = document.getElementById('student-avatar-fbx');

            if (titleEl) titleEl.textContent = AVATAR_LOADING_TEXT.title;

            if (container) container.style.display = 'none';
            if (img2D) img2D.style.display = SHOW_2D_DURING_LOADING ? 'block' : 'none';
            if (overlay) overlay.classList.remove('hidden');
        }

        function hideAvatarLoading() {
            const overlay = document.getElementById('avatar-loading-overlay');
            if (overlay) overlay.classList.add('hidden');
        }

        // 當逾時 (15秒) 或無 WebGL 時，收起 Loading 卡片並亮出 2D 圖片保底
        function show2DFallback(reasonLog, lock2D = false) {
            if (loadTimeoutId) {
                clearTimeout(loadTimeoutId);
                loadTimeoutId = null;
            }
            if (lock2D) isWebGLUnsupported = true;
            hideAvatarLoading();
            if (reasonLog) console.info("ℹ️ [2D Fallback]", reasonLog);

            const container = document.getElementById('student-avatar-fbx');
            const img2D = document.getElementById('student-avatar-2d');
            if (container) container.style.display = 'none';
            if (img2D) img2D.style.display = 'block';
        }

        // 當 3D 模型準備完成時，收起 Loading 卡片與 2D 圖，亮出唯一的 3D 舞台
        function activate3DStage() {
            if (loadTimeoutId) {
                clearTimeout(loadTimeoutId);
                loadTimeoutId = null;
            }
            hideAvatarLoading();

            const container = document.getElementById('student-avatar-fbx');
            const img2D = document.getElementById('student-avatar-2d');
            if (img2D) img2D.style.display = 'none';
            if (container) {
                container.style.display = 'flex';
                if (renderer && renderer.domElement && !container.contains(renderer.domElement)) {
                    container.innerHTML = '';
                    container.appendChild(renderer.domElement);
                }
            }
            syncCanvasSize();
            setTimeout(syncCanvasSize, 60);
        }

        // 安全清除舊模型，100% 杜絕切換 Session 時 3D 物件重疊
        function clearExisting3DAvatar() {
            if (mixer) {
                mixer.stopAllAction();
                if (currentAvatarObject) mixer.uncacheRoot(currentAvatarObject);
                mixer = null;
                currentAction = null;
            }
            if (scene && currentAvatarObject) {
                scene.remove(currentAvatarObject);
                currentAvatarObject.traverse((child) => {
                    if (child.isMesh && child.geometry) {
                        child.geometry.dispose();
                    }
                });
                currentAvatarObject = null;
            }
        }

        window.test2DFallback = function() {
            show2DFallback("Manual test triggered via window.test2DFallback()", true);
        };

        function syncCanvasSize() {
            const container = document.getElementById('student-avatar-fbx');
            if (!container || !renderer || !camera) return;
            const w = container.clientWidth || 600;
            const h = container.clientHeight || 520;
            if (w > 0 && h > 0) {
                camera.aspect = w / h;
                camera.updateProjectionMatrix();
                renderer.setSize(w, h);
            }
        }

        function ensureThreeInitialized() {
            if (renderer && scene && camera) return true;

            const testCanvas = document.createElement('canvas');
            const gl = testCanvas.getContext('webgl2') || testCanvas.getContext('webgl') || testCanvas.getContext('experimental-webgl');
            if (!gl) {
                isWebGLUnsupported = true;
                return false;
            }

            scene = new THREE.Scene();
            camera = new THREE.PerspectiveCamera(FBX_CAMERA_CONFIG.fov, 600 / 520, 0.1, 100);

            renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true, powerPreference: 'default' });
            renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
            renderer.setClearColor(0x000000, 0);
            renderer.outputColorSpace = THREE.SRGBColorSpace;
            renderer.toneMapping = THREE.LinearToneMapping;
            renderer.toneMappingExposure = 1.25;

            renderer.domElement.addEventListener('webglcontextlost', (e) => {
                e.preventDefault();
                show2DFallback("WebGL context lost on user GPU.", true);
            }, false);

            scene.add(new THREE.AmbientLight(0xffffff, 1.0));
            const hemiLight = new THREE.HemisphereLight(0xffffff, 0xdcdcdc, 1.4);
            hemiLight.position.set(0, 10, 0);
            scene.add(hemiLight);

            const keyLight = new THREE.DirectionalLight(0xffffff, 1.6);
            keyLight.position.set(2, 4, 4);
            scene.add(keyLight);

            const fillLight = new THREE.DirectionalLight(0xffffff, 1.0);
            fillLight.position.set(-2, 2, 5);
            scene.add(fillLight);

            return true;
        }

        window.loadFBXAvatar = function(fbxPath) {
            const container = document.getElementById('student-avatar-fbx');
            const img2D = document.getElementById('student-avatar-2d');
            if (!container) return;

            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('force2d') === '1' || isWebGLUnsupported) {
                show2DFallback("Forced 2D or WebGL unsupported", true);
                return;
            }

            if (!resizeObserverAttached && typeof ResizeObserver !== 'undefined') {
                const ro = new ResizeObserver(() => syncCanvasSize());
                ro.observe(container);
                resizeObserverAttached = true;
            }

            const targetUrl = encodeURI(fbxPath);

            // 情況 A：3D 模型已經載入過，切換 Session 時直接 0 秒顯示唯一實例！
            if (fbxLoaded && currentAvatarObject && loadedFbxUrl === targetUrl) {
                activate3DStage();
                return;
            }

            // 情況 B：同一個模型正在背景下載中（例如剛點 Start 又馬上點左側切換 Session）
            if (loadedFbxUrl === targetUrl && activeLoadRequestId > 0 && !fbxLoaded) {
                // 若還沒逾時，維持顯示 Loading 卡片，不重複發起第二次請求！
                if (!img2D || img2D.style.display !== 'block') {
                    showAvatarLoading();
                }
                return;
            }

            // 💡 情況 C：首次開始載入 3D ➔ 立即顯示 Loading 卡片 ("Mei-Ling is heading over to you...")！
            showAvatarLoading();

            if (loadTimeoutId) clearTimeout(loadTimeoutId);
            loadTimeoutId = setTimeout(() => {
                if (!fbxLoaded) {
                    show2DFallback(`3D loading timed out after ${FALLBACK_TIMEOUT_MS / 1000}s.`, false);
                }
            }, FALLBACK_TIMEOUT_MS);

            try {
                if (!ensureThreeInitialized()) {
                    show2DFallback("WebGL initialization failed.", true);
                    return;
                }

                const myRequestId = ++activeLoadRequestId;
                loadedFbxUrl = targetUrl;

                const loader = new FBXLoader();
                loader.load(
                    targetUrl,
                    (object) => {
                        if (myRequestId !== activeLoadRequestId || isWebGLUnsupported) {
                            return;
                        }
                        if (!ALLOW_LATE_3D_UPGRADE && img2D && img2D.style.display === 'block' && !SHOW_2D_DURING_LOADING) {
                            return;
                        }

                        clearExisting3DAvatar();

                        const box = new THREE.Box3().setFromObject(object);
                        const size = box.getSize(new THREE.Vector3());
                        const scaleFactor = size.y > 0 ? (2.0 / size.y) : 0.01;
                        object.scale.setScalar(scaleFactor);
                        object.rotation.y = THREE.MathUtils.degToRad(FBX_CAMERA_CONFIG.rotationDeg);

                        object.traverse((child) => {
                            if (child.isMesh) child.frustumCulled = false;
                        });

                        currentAvatarObject = object;
                        scene.add(object);

                        if (object.animations && object.animations.length > 0) {
                            mixer = new THREE.AnimationMixer(object);
                            currentAction = mixer.clipAction(object.animations[0]);
                            currentAction.play();
                            currentAction.timeScale = 0.25;
                            mixer.update(0);
                        }
                        object.updateMatrixWorld(true);

                        let centerSpineBone = null;
                        let focusBone = null;
                        object.traverse((child) => {
                            if (child.isBone) {
                                const n = child.name.toLowerCase();
                                if (!centerSpineBone && (n.includes('spine') || n.includes('hips'))) {
                                    centerSpineBone = child;
                                }
                                if (n.includes('spine2') || n.includes('upperchest')) {
                                    focusBone = child;
                                } else if (!focusBone && (n.includes('neck') || n.includes('head'))) {
                                    focusBone = child;
                                }
                            }
                        });

                        if (centerSpineBone) {
                            const spineWorldPos = new THREE.Vector3();
                            centerSpineBone.getWorldPosition(spineWorldPos);
                            object.position.x -= spineWorldPos.x;
                            object.position.z -= spineWorldPos.z;
                        } else {
                            const animatedBox = new THREE.Box3().setFromObject(object);
                            const animatedCenter = animatedBox.getCenter(new THREE.Vector3());
                            object.position.x -= animatedCenter.x;
                            object.position.z -= animatedCenter.z;
                        }
                        object.updateMatrixWorld(true);

                        let targetY;
                        if (focusBone) {
                            const bonePos = new THREE.Vector3();
                            focusBone.getWorldPosition(bonePos);
                            targetY = bonePos.y + FBX_CAMERA_CONFIG.offsetY;
                        } else {
                            const finalBox = new THREE.Box3().setFromObject(object);
                            targetY = finalBox.min.y + (finalBox.max.y - finalBox.min.y) * 0.75 + FBX_CAMERA_CONFIG.offsetY;
                        }

                        const targetX = FBX_CAMERA_CONFIG.offsetX;
                        camera.position.set(targetX, targetY + 0.04, FBX_CAMERA_CONFIG.camZ);
                        camera.lookAt(targetX, targetY, 0);

                        fbxLoaded = true;
                        // 💡 3D 載入完成，自動隱藏 Loading 卡片並亮出 3D Mei-Ling！
                        activate3DStage();

                        if (!animationFrameId) {
                            animate();
                        }
                    },
                    undefined,
                    (error) => {
                        if (myRequestId !== activeLoadRequestId) return;
                        loadedFbxUrl = "";
                        show2DFallback(error, true);
                    }
                );
            } catch (err) {
                loadedFbxUrl = "";
                show2DFallback(err, true);
            }
        };

        window.setFBXAvatarState = function(state) {
            if (!currentAction) return;
            currentAction.timeScale = (state === 'talking') ? 1.0 : 0.25;
        };

        function animate() {
            animationFrameId = requestAnimationFrame(animate);
            const delta = clock.getDelta();
            if (mixer) mixer.update(delta);
            if (renderer && scene && camera) {
                renderer.render(scene, camera);
            }
        }
    </script>
</body>
</html>