"""
Challenger 2.0 - Offline Pedagogical Knowledge Base Builder (challenger_2.py)
用途：在本地端讀取 docs/ 資料夾中的教學文獻 PDF，清理並切分段落後，
      透過 Azure OpenAI 提煉出結構化的教學指導原則，匯出為 pedagogy_kb.json 供 PHP 線上檢索使用。
"""

import os
import re
import json
import glob
import dotenv
from pypdf import PdfReader
from openai import AzureOpenAI

# ==========================================
# 1. 可調整參數設定區 (Configuration)
# ==========================================
CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
DOCS_DIR = os.path.join(CURRENT_DIR, "docs")               # 存放參考 PDF 的資料夾路徑
OUTPUT_JSON = os.path.join(CURRENT_DIR, "pedagogy_kb.json") # 匯出的 JSON 知識庫路徑
ENV_PATH = os.path.join(CURRENT_DIR, "..", "chatbot.env")   # Azure OpenAI 金鑰設定檔路徑

CHAT_MODEL = "gpt-4o-mini"     # Azure OpenAI 部署模型名稱
CHUNK_SIZE = 1800              # 每個文字切塊的最大字元數
CHUNK_OVERLAP = 200            # 相鄰切塊的重疊字元數（避免語意被切斷）
MAX_CHUNKS_PER_FILE = 30       # 單一 PDF 最多處理幾個切塊（防止 400 頁書籍一次消耗過多 Token，設為 None 則處理全部）
USE_AI_ENRICHMENT = True       # True: 使用 AI 自動提煉重點與關鍵字 | False: 僅做純文字切塊與規則關鍵字提取

# 載入環境變數與初始化 Azure OpenAI 客戶端
dotenv.load_dotenv(ENV_PATH)
OPENAI_API_KEY = os.environ.get("OPENAI_API_KEY", "")
ENDPOINT = os.environ.get("ENDPOINT", "")
API_VERSION = os.environ.get("API_VERSION", "2024-02-15-preview")

client = None
if USE_AI_ENRICHMENT and OPENAI_API_KEY and ENDPOINT:
    client = AzureOpenAI(
        azure_endpoint=ENDPOINT,
        api_key=OPENAI_API_KEY,
        api_version=API_VERSION
    )


# ==========================================
# 2. 文字清理與切塊函式 (Text Cleaning & Chunking)
# ==========================================
def clean_text(text):
    """移除 PDF 常見的斷行連字號與多餘空白字元"""
    text = re.sub(r'(\w+)-\s*\n\s*(\w+)', r'\1\2', text)  # 修復跨行英文單字 (如 assess-\nment)
    text = re.sub(r'\s+', ' ', text)                      # 將多個換行與空白合併為單一空白
    return text.strip()


def extract_chunks_from_pdf(pdf_path, chunk_size=CHUNK_SIZE, overlap=CHUNK_OVERLAP):
    """讀取單一 PDF 檔案並切分為帶有頁碼來源的文字區塊"""
    reader = PdfReader(pdf_path)
    filename = os.path.basename(pdf_path)
    chunks = []
    buffer_text = ""
    start_page = 1

    for page_idx, page in enumerate(reader.pages):
        raw_page_text = page.extract_text() or ""
        cleaned = clean_text(raw_page_text)
        if len(cleaned) < 80:  # 略過空白頁或純標題頁
            continue

        if not buffer_text:
            start_page = page_idx + 1
        buffer_text += " " + cleaned

        # 當累積字數達到 CHUNK_SIZE 時進行切塊
        while len(buffer_text) >= chunk_size:
            chunk_str = buffer_text[:chunk_size].strip()
            chunks.append({
                "source_file": filename,
                "pages": f"p.{start_page}-{page_idx + 1}",
                "raw_text": chunk_str
            })
            # 保留重疊區段，確保上下文連貫
            buffer_text = buffer_text[chunk_size - overlap:]
            start_page = page_idx + 1

    # 收尾剩餘文字
    if len(buffer_text.strip()) > 150:
        chunks.append({
            "source_file": filename,
            "pages": f"p.{start_page}-{len(reader.pages)}",
            "raw_text": buffer_text.strip()
        })

    return chunks


# ==========================================
# 3. AI 知識提煉與結構化函式 (AI Enrichment)
# ==========================================
def enrich_chunk_with_ai(chunk, index_id):
    """呼叫 Azure OpenAI 將原始段落轉化為適合 GTA 評估與檢索的 JSON 條目"""
    prompt = f"""
You are building a pedagogical RAG knowledge base for training university Graduate Teaching Assistants (GTAs).
Analyze the following excerpt from "{chunk['source_file']}" ({chunk['pages']}):

\"\"\"{chunk['raw_text']}\"\"\"

If this excerpt contains ONLY copyright notices, acknowledgments, table of contents, or bibliography with NO actionable teaching/communication insight, return:
{{"skip": true}}

Otherwise, extract a concise, actionable pedagogical entry in strict JSON format:
{{
  "skip": false,
  "topic_title": "Short name of the technique or principle (e.g., Muddiest Point / ConcepTest Questioning)",
  "personas": ["Choose 1-3 relevant personas from: The Skeptic, The Confused-but-Eager, The Debater, The Ordinary"],
  "keywords": ["5 to 8 lowercase keywords a student or GTA might use when this strategy applies"],
  "guideline": "2-3 clear sentences explaining how a GTA should apply this principle when communicating with a student and how an educator evaluates it."
}}
Return ONLY valid JSON without markdown code fences.
"""
    try:
        response = client.chat.completions.create(
            model=CHAT_MODEL,
            temperature=0.2,
            max_tokens=400,
            messages=[{"role": "user", "content": prompt}]
        )
        reply = response.choices[0].message.content.strip()
        # 移除可能出現的 ```json 標記
        reply = re.sub(r'^```json\s*|\s*```$', '', reply, flags=re.MULTILINE)
        data = json.loads(reply)

        if data.get("skip") is True:
            return None

        return {
            "id": f"KB_{index_id:03d}",
            "source": f"{chunk['source_file']} ({chunk['pages']}) - {data.get('topic_title', 'Pedagogy')}",
            "personas": data.get("personas", ["The Confused-but-Eager"]),
            "keywords": [k.lower() for k in data.get("keywords", [])],
            "guideline": data.get("guideline", "")
        }
    except Exception as e:
        print(f"  [!] AI 解析第 {index_id} 區塊時略過 ({e})")
        return None


def fallback_rule_entry(chunk, index_id):
    """當未啟用 AI 時的純規則轉換備案"""
    words = re.findall(r'\b[a-z]{5,}\b', chunk["raw_text"].lower())
    common_kws = list(dict.fromkeys(words))[:8]
    return {
        "id": f"KB_{index_id:03d}",
        "source": f"{chunk['source_file']} ({chunk['pages']})",
        "personas": ["The Skeptic", "The Confused-but-Eager", "The Debater", "The Ordinary"],
        "keywords": common_kws,
        "guideline": chunk["raw_text"][:450] + "..."
    }


# ==========================================
# 4. 主執行流程 (Main Pipeline)
# ==========================================
def build_knowledge_base():
    if not os.path.exists(DOCS_DIR):
        os.makedirs(DOCS_DIR)
        print(f"📁 已自動建立資料夾：{DOCS_DIR}")
        print("👉 請將你的參考 PDF 檔案（如 CATs 與 Peer Instruction）放入 docs/ 資料夾後，再執行一次本腳本！")
        return

    pdf_files = glob.glob(os.path.join(DOCS_DIR, "*.pdf"))
    if not pdf_files:
        print(f"⚠️ 在 {DOCS_DIR} 中找不到任何 .pdf 檔案！請放入 PDF 後重試。")
        return

    knowledge_base = []
    entry_counter = 1

    for pdf_path in pdf_files:
        fname = os.path.basename(pdf_path)
        print(f"\n📖 正在讀取並切分檔案：{fname} ...")
        chunks = extract_chunks_from_pdf(pdf_path)
        print(f"   共切分為 {len(chunks)} 個區塊。")

        if MAX_CHUNKS_PER_FILE is not None and len(chunks) > MAX_CHUNKS_PER_FILE:
            print(f"   ⚡ 套用安全上限 MAX_CHUNKS_PER_FILE={MAX_CHUNKS_PER_FILE}（僅處理前 {MAX_CHUNKS_PER_FILE} 個區塊）")
            chunks = chunks[:MAX_CHUNKS_PER_FILE]

        for idx, ch in enumerate(chunks, start=1):
            print(f"   處理進度 [{idx}/{len(chunks)}] ({ch['pages']})...", end="\r")
            if client is not None:
                entry = enrich_chunk_with_ai(ch, entry_counter)
            else:
                entry = fallback_rule_entry(ch, entry_counter)

            if entry:
                knowledge_base.append(entry)
                entry_counter += 1

        print(f"\n   ✅ {fname} 處理完成！目前累計有效知識條目：{len(knowledge_base)} 筆。")

    with open(OUTPUT_JSON, "w", encoding="utf-8") as f:
        json.dump(knowledge_base, f, ensure_ascii=False, indent=2)

    print(f"\n🎉 成功匯出知識庫檔案：{OUTPUT_JSON}（共 {len(knowledge_base)} 筆精選教學策略）")
    print("🚀 現在只需將 pedagogy_kb.json 上傳至伺服器的 rolePlay/ 目錄即可生效！")


if __name__ == "__main__":
    build_knowledge_base()