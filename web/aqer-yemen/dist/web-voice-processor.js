class AqariVoiceProcessor extends AudioWorkletProcessor {
  constructor() {
    super();
    this.remaining = sampleRate * 30;
    this.chunk = new Float32Array(2048);
    this.used = 0;
    this.running = true;
    this.silentSamples = 0;
    this.heardSpeech = false;
    this.levelSamples = 0;
    this.port.onmessage = event => {
      if (event.data === 'stop') this.finish();
    };
  }

  flush() {
    if (!this.used) return;
    const samples = this.chunk.slice(0, this.used);
    this.port.postMessage(samples, [samples.buffer]);
    this.used = 0;
  }

  finish() {
    if (!this.running) return;
    this.flush();
    this.running = false;
    this.port.postMessage('done');
  }

  process(inputs) {
    const input = inputs[0]?.[0];
    if (!input || !this.running) return this.running;
    let energy = 0;
    for (const value of input) energy += value * value;
    const rms = Math.sqrt(energy / input.length);
    if (rms > .008) { this.heardSpeech = true; this.silentSamples = 0; }
    else if (this.heardSpeech) this.silentSamples += input.length;
    this.levelSamples += input.length;
    if (this.levelSamples >= sampleRate / 20) {
      this.levelSamples = 0;
      this.port.postMessage({type:'level',value:Math.min(1,rms * 8)});
    }
    for (const sample of input) {
      this.chunk[this.used++] = sample;
      if (this.used === this.chunk.length) this.flush();
      if (--this.remaining <= 0) { this.finish(); break; }
    }
    if (this.silentSamples >= sampleRate * 3) this.finish();
    return this.running;
  }
}

registerProcessor('aqari-voice', AqariVoiceProcessor);
