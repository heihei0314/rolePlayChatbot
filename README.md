# Challenger 2.0 — Immersive AI Role-Play Trainer for GTAs

**Challenger 2.0** is an interactive, pedagogy-grounded AI simulation platform designed to train Graduate Teaching Assistants (GTAs) in handling student inquiries, misconceptions, and challenging post-tutorial conversations.

---

## 1. Key Features & Architecture

* **AV-Safe Pure PHP + cURL Architecture (`challenger_2.php`)**:
  * Communicates directly with Azure OpenAI REST APIs via standard HTTPS `cURL` without any `shell_exec()`, `exec()`, or system-level calls, passing strict university Apache antivirus/Webshell scanners.
* **Immersive "Avatar Stage" UI**:
  * Features **Mei-Ling** (`images/Mei-Ling.png`) with dynamic CSS state animations (`idle` breathing, `thinking` focus glow, and `talking` pulse) plus a future-ready `<model-viewer>` slot for `.glb`/`.gltf` 3D assets.
  * Uses a single **top-right speech bubble** for face-to-face immersion, paired with a slide-out **Full Chat History** drawer.
* **Practice Modes & Personas**:
  * **4 Personas**: *The Confused-but-Eager*, *The Skeptic*, *The Debater*, and *The Ordinary*.
  * **5 Practice Modes**: *Free Handling*, *Asking for Grading*, *Arguing a Concept*, *Fishing for Answers*, and *Custom Scenario*.
* **Pedagogical RAG & Guidance-Only Tips**:
  * Grounded in *Classroom Assessment Techniques (Angelo & Cross, 1993)* and *Peer Instruction (Crouch & Mazur, 2001)*.
  * **Offline Knowledge Builder (`challenger_2.py`)**: Chunks and enriches reference PDFs locally into `pedagogy_kb.json`.
  * **Guidance-Only Hints**: Provides non-clickable strategic reflection prompts (zero pre-written answers) so GTAs must formulate their own responses.
* **Free TTS with Auto-Cleanup**:
  * Generates natural English MP3 speech files into `/rolePlay/voice/` via PHP `cURL` (with Web Speech API fallback) and automatically deletes played/interrupted/expired audio files to conserve server disk space.
* **Session Logging & Renaming**:
  * Saves conversation threads to `history/{uid}.json` (compatible with legacy `writeHistory.php`), logs usage metrics to Google Apps Script, and allows users to **rename** past sessions directly from the left sidebar.

---

## 2. Directory Structure

```text
/var/www/html/chatbot/
├── chatbot.env                  # Azure OpenAI credentials (kept outside rolePlay/)
└── rolePlay/
    ├── challenger_2.php         # Main web application & safe PHP API endpoints
    ├── pedagogy_kb.json         # Lightweight RAG knowledge base queried by PHP
    ├── writeHistory.php         # Legacy history endpoint (kept untouched for compatibility)
    ├── README.md                # Project documentation & testing protocol
    ├── images/
    │   └── Mei-Ling.png         # 2D student character portrait
    ├── history/                 # Writable (775/777): stores {uid}.json session logs
    ├── voice/                   # Writable (775/777): temporary MP3 TTS cache (auto-deleted)
    └── challenger_2.py          # [Local Dev Only] Offline PDF-to-JSON RAG builder
```

---

## 3. Setup & Deployment Guide

### A. Environment Configuration (`../chatbot.env`)
Ensure `chatbot.env` exists one level above `rolePlay/`:
```ini
OPENAI_API_KEY="your_azure_openai_api_key"
ENDPOINT="[https://your-resource-name.openai.azure.com](https://your-resource-name.openai.azure.com)"
API_VERSION="2024-02-15-preview"
DEPLOYMENT_NAME="gpt-4o-mini"
```

### B. Optional Offline RAG Update (Local Machine Only)
1. Place reference PDFs inside `rolePlay/docs/`.
2. Run locally:
   ```bash
   pip install pypdf python-dotenv openai
   python challenger_2.py
   ```
3. Upload the generated `pedagogy_kb.json` to the server's `rolePlay/` directory. (`challenger_2.py` does not need to be uploaded to the production server.)

### C. Apache Server Deployment
1. Upload `challenger_2.php`, `pedagogy_kb.json`, and `images/Mei-Ling.png` to `/var/www/html/chatbot/rolePlay/`.
2. Ensure folder permissions allow Apache write/delete access:
   ```bash
   chmod 775 /var/www/html/chatbot/rolePlay/history
   chmod 775 /var/www/html/chatbot/rolePlay/voice
   ```

---

## 4. Full Testing Protocol

Execute the following 8 test suites after deployment to verify end-to-end functionality and security compliance.

### Suite 1: Antivirus & Deployment Persistence
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **1.1** | Upload `challenger_2.php` to `/var/www/html/chatbot/rolePlay/`, wait 30 seconds, and refresh SFTP directory. | `challenger_2.php` remains intact on the server and is not quarantined/deleted. | [ ] |
| **1.2** | Open `challenger_2.php` without URL parameters (`.../challenger_2.php`). | Page loads cleanly; bottom-left sidebar displays `User ID: guest`. | [ ] |
| **1.3** | Open with UID parameter (`.../challenger_2.php?uid=gta_test01`). | Bottom-left sidebar displays `User ID: gta_test01`. | [ ] |

### Suite 2: Setup & Practice Scenarios
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **2.1** | Select `✏️ Custom Scenario` in the Practice Mode dropdown. | Full-width custom scenario textarea expands smoothly; clicking `Start Role-Play` while empty triggers a validation alert. | [ ] |
| **2.2** | Select `📝 Asking for Grading`, enter Topic `Binary Search Trees`, and click `Start Role-Play`. | Stage loads with top-left pill `🎬 Scenario: Asking for Grading`; Mei-Ling immediately opens by disputing marks on her work. | [ ] |
| **2.3** | Start a new challenge with `⚡ Arguing a Concept` and `🎣 Fishing for Answers`. | Mei-Ling opens by challenging a concept or asking directly for homework solutions, matching the chosen persona's tone. | [ ] |

### Suite 3: Avatar Stage, Navigation & Guidance-Only Tips
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **3.1** | Observe Mei-Ling's portrait frame across a conversation turn. | Frame breathes gently (`idle`), glows indigo while waiting (`thinking`), and pulses emerald while speaking (`talking`). | [ ] |
| **3.2** | Mid-conversation, click `📖 Communication Tutorial` in the left sidebar, then click `Role-Play Session`. | Tutorial tab displays CATs/PI cards; switching back restores the exact active conversation state without data loss. | [ ] |
| **3.3** | Click the `💡` Lightbulb button next to the input box and click on any tip card. | Popover displays pedagogical reflection principles only (no sample dialogue); clicking a card does **not** populate `#chat-input`. | [ ] |

### Suite 4: Voice Synthesis & Auto-Deletion (`/rolePlay/voice`)
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **4.1** | Start a session with `Voice: ON` and inspect `/rolePlay/voice/` while Mei-Ling speaks. | An `output_<timestamp>_<rand>.mp3` file is created and played clearly. | [ ] |
| **4.2** | Wait for Mei-Ling's audio playback to finish completely, then refresh `/rolePlay/voice/`. | `action=delete_audio` fires automatically; the `.mp3` file is deleted from `/rolePlay/voice/`. | [ ] |
| **4.3** | While Mei-Ling is mid-sentence, send a reply or click `Voice: ON` to mute (`Muted`). | Playback stops immediately and the interrupted `.mp3` file is deleted from `/rolePlay/voice/`. | [ ] |

### Suite 5: Multi-Turn Alignment & First-Click "End & Review"
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **5.1** | Reply to Mei-Ling for 2 turns, then click `End & Review` **once**. | On the **very first click**, Mei-Ling does NOT act as a tutor; she gives a 1-sentence wrap-up followed immediately by `📚 From the Student's View` and `👩‍🏫 From the Experienced Educator's View`. | [ ] |
| **5.2** | Start a fresh session and click `End & Review` immediately after Mei-Ling's opening question (0 GTA replies). | System still outputs structured feedback on the first click (noting the session ended before the GTA explained) and disables input controls. | [ ] |
| **5.3** | Verify Educator Feedback content against `pedagogy_kb.json`. | Educator feedback explicitly references CATs (e.g., *Muddiest Point*, *Directed Paraphrasing*) or *Peer Instruction* strategies. | [ ] |

### Suite 6: History Persistence, Drawer & Session Renaming
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **6.1** | Complete a turn and check `rolePlay/history/gta_test01.json` and Left Sidebar `Past Sessions`. | JSON file updates in valid `writeHistory.php` format; session appears at the top of `Past Sessions`. | [ ] |
| **6.2** | Click the `✏️` (Rename) icon next to an **active** session in `Past Sessions` and rename it to `BST Grading Practice`. | Sidebar title updates immediately to `BST Grading Practice`; sending another message appends to `BST Grading Practice` without creating a duplicate entry. | [ ] |
| **6.3** | Refresh the browser (`F5`), click `BST Grading Practice` in `Past Sessions`. | Slide-out drawer opens on the right showing the renamed title and the complete conversation transcript. | [ ] |
