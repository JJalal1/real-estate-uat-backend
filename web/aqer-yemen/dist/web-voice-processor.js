class AqariVoiceProcessor extends AudioWorkletProcessor {
  constructor() {
    super();
    this.remaining = sampleRate * 30;
    this.chunk = new Float32Array(2048);
    this.used = 0;
    this.running = true;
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
    for (const sample of input) {
      this.chunk[this.used++] = sample;
      if (this.used === this.chunk.length) this.flush();
      if (--this.remaining <= 0) { this.finish(); break; }
    }
    return this.running;
  }
}

registerProcessor('aqari-voice', AqariVoiceProcessor);
