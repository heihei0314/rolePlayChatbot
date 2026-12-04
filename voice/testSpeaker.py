from TTS.api import TTS


text = "This is a test."

tts = TTS('tts_models/en/vctk/vits', progress_bar=False)
for speaker in tts.speakers[11:20]:  # Test first 5 speakers
    output_file = f"test_{speaker}.wav"
    tts.tts_to_file(text=text, file_path=output_file, speaker=speaker)
    print(f"Generated {output_file} for speaker {speaker}")
    
'''
tts = TTS('tts_models/en/jenny/jenny', progress_bar=False)
output_file = "test_jenny.wav"
tts.tts_to_file(text=text, file_path=output_file, speaker=None)
print(f"Generated {output_file} for speaker Jenny")
'''