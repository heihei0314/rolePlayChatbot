# Challenger 2.0 — Immersive AI Role-Play Trainer for GTAs

**Challenger 2.0** is an interactive, pedagogy-grounded AI simulation platform designed to train Graduate Teaching Assistants (GTAs) in handling student inquiries, misconceptions, personal difficulties, and challenging post-tutorial conversations.

---

## 1. Key Features & Architecture

* **AV-Safe Pure PHP + cURL Architecture (`challenger_2.php`)**:
  * Communicates directly with Azure OpenAI REST APIs via standard HTTPS `cURL` without any `shell_exec()`, `exec()`, or system-level calls, passing strict university Apache antivirus/Webshell scanners.
* **Immersive "Avatar Stage" UI & Responsive Layout (`mobile.css`)**:
  * Renders **Mei-Ling** via Three.js (`FBXLoader` loading `images/Mei-Ling_mixamo.fbx`) with dynamic `idle`, `thinking`, and `talking` states, an automatic 15-second fallback to the 2D portrait (`images/Mei-Ling.png`), and responsive styles for mobile and `<iframe>` embedding.
  * Displays floating conversation bubbles in the stage with a slide-out **Full Chat History** drawer and a dedicated **Communication Tips** tab.
* **Practice Modes, Personas & Detail-Probing Dialogue**:
  * **4 Personas**: *The Confused-but-Eager*, *The Skeptic*, *The Debater*, and *The Ordinary*.
  * **5 Practice Modes**: *Free Handling*, *Asking for Grading*, *Arguing a Concept*, *Fishing for Answers*, and *Custom Scenario*.
  * **Contextual Follow-Up**: When a GTA gives a vague or surface-level response (such as `"sure"` or `"ok"`) without addressing practical execution details, course policies, or conceptual steps, Mei-Ling stays in character to probe further rather than exiting prematurely.
* **Voice Input, Guidance-Only Dynamic Tips & Pedagogical RAG**:
  * Supports browser voice input (Web Speech API) alongside text input.
  * **Dynamic Tips (`get_dynamic_hints`)**: Generates concise strategic coaching prompts on demand without providing pre-written scripts.
  * **Offline Knowledge Builder (`challenger_2.py`)**: Chunks and enriches reference PDFs locally into `pedagogy_kb.json` using incremental updates while preserving protected custom entries (`CWC_01`, `CWC_02`).
* **HKUST Student Wellbeing Guideline Integration (Oct 2026)**:
  * Detects student personal or psychological distress across scenarios and conversations, injects HKUST Counseling and Wellness Center (CWC) Oct 2026 guidance into dynamic tips, RAG reference, and structured feedback, and displays a wellbeing guideline card at the bottom of the review with campus emergency contact `(852) 2358 8999` and a link to the official faculty/staff advice page.
* **Free TTS with Auto-Cleanup**:
  * Generates English MP3 speech files into `/rolePlay/voice/` via PHP `cURL` (with Web Speech API fallback) and automatically deletes played, interrupted, or expired files.
* **Session Logging, Google Sheet Metrics & Session Renaming**:
  * Saves threads to `history/{uid}.json`, logs activity/message/token metrics with standardized `YYYY-MM-DD HH:mm:ss` timestamps, and lets users rename past sessions from the sidebar.

---

## 2. Directory Structure

```text
/var/www/html/chatbot/
├── chatbot.env                  # Azure OpenAI credentials (kept outside rolePlay/)
└── rolePlay/
    ├── challenger_2.php         # Main web application & PHP API endpoints
    ├── mobile.css               # Responsive & iframe layout styles
    ├── pedagogy_kb.json         # RAG knowledge base queried by PHP
    ├── README.md                # Project documentation & testing protocol
    ├── images/
    │   ├── Mei-Ling_mixamo.fbx  # 3D student character model & animation
    │   └── Mei-Ling.png         # 2D student character portrait fallback
    ├── history/                 # Writable (775/777): stores {uid}.json session logs
    ├── voice/                   # Writable (775/777): temporary MP3 TTS cache (auto-deleted)
    └── challenger_2.py          # [Local Dev Only] Incremental PDF-to-JSON RAG builder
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
1. Place new reference PDFs inside `rolePlay/docs/`.
2. Run locally (existing PDFs and protected entries such as `CWC_01` and `CWC_02` are preserved automatically):
   ```bash
   pip install pypdf python-dotenv openai
   python challenger_2.py
   ```
3. Upload the updated `pedagogy_kb.json` to the server's `rolePlay/` directory (`challenger_2.py` does not need to be uploaded to the production server).

### C. Apache Server Deployment
1. Upload `challenger_2.php`, `mobile.css`, `pedagogy_kb.json`, `images/Mei-Ling_mixamo.fbx`, and `images/Mei-Ling.png` to `/var/www/html/chatbot/rolePlay/`.
2. Ensure folder permissions allow Apache write/delete access:
   ```bash
   chmod 775 /var/www/html/chatbot/rolePlay/history
   chmod 775 /var/www/html/chatbot/rolePlay/voice
   ```

---

## 4. Full Testing Protocol

Execute the following test suites after deployment to verify end-to-end functionality and security compliance.

### Suite 1: Antivirus & Deployment Persistence
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **1.1** | Upload `challenger_2.php` to `/var/www/html/chatbot/rolePlay/`, wait 30 seconds, and refresh SFTP directory. | `challenger_2.php` remains intact on the server and is not quarantined/deleted. | [ ] |
| **1.2** | Open `challenger_2.php` without URL parameters (`.../challenger_2.php`). | Page loads cleanly; bottom-left sidebar displays `User ID: Guest` (or configured guest ID). | [ ] |
| **1.3** | Open with UID parameter (`.../challenger_2.php?uid=gta_test01`). | Bottom-left sidebar displays `User ID: gta_test01`. | [ ] |

### Suite 2: Setup, Practice Scenarios & Detail Probing
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **2.1** | Select `✏️ Custom Scenario` in the Practice Mode dropdown. | Custom scenario textarea expands; clicking `Start Role-Play` while empty triggers a validation alert. | [ ] |
| **2.2** | Select `📝 Asking for Grading`, enter Topic `Binary Search Trees`, and click `Start Role-Play`. | Stage loads with active scenario badge; Mei-Ling opens by disputing marks on her work. | [ ] |
| **2.3** | In a scenario, reply briefly with `"sure"` when practical execution or policy details remain unresolved. | Mei-Ling does not end prematurely; she stays in character and asks follow-up questions to clarify details. | [ ] |

### Suite 3: Avatar Stage, Navigation & Guidance-Only Tips
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **3.1** | Observe Mei-Ling's avatar across `idle`, `thinking`, and `talking` states. | 3D avatar (or 2D fallback) renders cleanly without square box artifacts and reflects state changes smoothly. | [ ] |
| **3.2** | Mid-conversation, click `Communication Tips` in the left sidebar, then switch back. | Tips tab displays communication strategies; switching back restores the exact active conversation. | [ ] |
| **3.3** | Click the `💡` Lightbulb button after Mei-Ling replies. | Popover displays concise strategic guidance tips (no pre-written copy-paste scripts). | [ ] |

### Suite 4: Voice Synthesis & Auto-Deletion (`/rolePlay/voice`)
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **4.1** | Start a session with `Voice: ON` and inspect `/rolePlay/voice/` while Mei-Ling speaks. | An `output_<timestamp>_<rand>.mp3` file is created and played clearly. | [ ] |
| **4.2** | Wait for Mei-Ling's audio playback to finish completely, then refresh `/rolePlay/voice/` | `action=delete_audio` fires automatically; the `.mp3` file is deleted from `/rolePlay/voice/`. | [ ] |
| **4.3** | While Mei-Ling is mid-sentence, send a reply or mute (`Muted`). | Playback stops immediately and the interrupted `.mp3` file is deleted from `/rolePlay/voice/`. | [ ] |

### Suite 5: End Feedback & HKUST Wellbeing Guideline Card
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **5.1** | End a session (via exit condition or `End & Get Feedback`). | System outputs structured student and educator feedback in the same response and disables input controls. | [ ] |
| **5.2** | Run a custom scenario involving student personal or psychological distress (e.g., insomnia, panic, overwhelm) and end the session. | Feedback includes mental wellbeing evaluation, and the HKUST Student Wellbeing Guideline card appears at the bottom with `(852) 2358 8999` and the official guideline link. | [ ] |
| **5.3** | Run a non-distress academic scenario and end the session. | Feedback renders normally without falsely displaying the HKUST wellbeing card. | [ ] |

### Suite 6: History Persistence, Drawer & Session Renaming
| ID | Test Step | Expected Result | Pass/Fail |
| :--- | :--- | :--- | :--- |
| **6.1** | Complete a turn and check `rolePlay/history/gta_test01.json` and `Past Sessions`. | JSON history updates cleanly; session appears in `Past Sessions`. | [ ] |
| **6.2** | Click the `✏️` (Rename) icon next to a session in `Past Sessions` and save a new name[cite: 1, 10]. | Sidebar title updates immediately without duplicating history entries[cite: 1, 10]. | [ ] |
| **6.3** | Refresh the browser (`F5`) and click the renamed session in `Past Sessions`[cite: 1, 10]. | Session restores cleanly with its transcript and applicable end cards[cite: 1, 8, 10]. | [ ] |
