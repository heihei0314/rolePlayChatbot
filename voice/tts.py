import sys
import base64
import re
def clean_text(text):
    # Remove emojis (Unicode ranges for emojis)
    emoji_pattern = re.compile(
        "["
        "\U0001F600-\U0001F64F"  # Emoticons
        "\U0001F300-\U0001F5FF"  # Symbols & Pictographs
        "\U0001F680-\U0001F6FF"  # Transport & Map Symbols
        "\U0001F700-\U0001F77F"  # Alchemical Symbols
        "\U0001F780-\U0001F7FF"  # Geometric Shapes Extended
        "\U0001F800-\U0001F8FF"  # Supplemental Arrows-C
        "\U0001F900-\U0001F9FF"  # Supplemental Symbols and Pictographs
        "\U0001FA00-\U0001FA6F"  # Chess Symbols
        "\U0001FA70-\U0001FAFF"  # Symbols and Pictographs Extended-A
        "\U00002700-\U000027BF"  # Dingbats
        "\U00002600-\U000026FF"  # Miscellaneous Symbols
        "]+", flags=re.UNICODE
    )
    # Remove emojis and non-essential symbols, keep alphanumeric, spaces, and basic punctuation
    cleaned_text = emoji_pattern.sub('', text)
    cleaned_text = re.sub(r'[”“*`‘.,/!?^]', '', cleaned_text)
    return cleaned_text

from TTS.api import TTS
def text_to_speech(text, output_file, gender="default2"):
    #select role
    VOICE_IDS = {
        'default': {'model': 'tts_models/en/ljspeech/tacotron2-DDC', 'speaker': None},
        'default2': {'model': 'tts_models/en/jenny/jenny', 'speaker': None},
        'female': {'model': 'tts_models/en/vctk/vits', 'speaker': 'p227'},  # Female voice
        'male': {'model': 'tts_models/en/vctk/vits', 'speaker': 'p226'},  # Male speaker
        'female2': {'model': 'tts_models/en/vctk/vits', 'speaker': 'p228'},
        'male2': {'model': 'tts_models/en/vctk/vits', 'speaker': 'p231'},
        'female3': {'model': 'tts_models/en/vctk/vits', 'speaker': 'p229'},
        'male3': {'model': 'tts_models/en/vctk/vits', 'speaker': 'p230'}
    }
    default_gender = 'female'

    #tts setting
    voice = VOICE_IDS.get(gender,VOICE_IDS[default_gender])    
    tts = TTS(model_name=voice['model'], progress_bar=False)

    #generate sound file
    try:
        if voice['speaker']:
            tts.tts_to_file(text=text, file_path=output_file, speaker=voice['speaker'])
        else:
            tts.tts_to_file(text=text, file_path=output_file)
    except Exception as e:
        print(f"Error: {str(e)}")
        sys.exit(1)

decoded_text = base64.b64decode(sys.argv[1]).decode('utf-8')
cleaned_text = clean_text(decoded_text)
output_file = sys.argv[2] if len(sys.argv) > 2 else "/var/www/html/chatbot/rolePlay/voice/output.mp3"
#print(output_file)

text_to_speech(cleaned_text, output_file)