import AVFoundation
import Flutter
import Speech
import UIKit

final class AqerSpeechBridge: NSObject, AVAudioRecorderDelegate {
  private enum MicrophonePermission {
    case granted, denied, undetermined
  }

  private final class Capture {
    let id: Int
    let wantsDictation: Bool
    var permissionPending = false
    var priorAudioSession: (AVAudioSession.Category, AVAudioSession.Mode, AVAudioSession.CategoryOptions)?
    var recorder: AVAudioRecorder?
    var clip: URL?
    var recognizer: SFSpeechRecognizer?
    var engine: AVAudioEngine?
    var request: SFSpeechAudioBufferRecognitionRequest?
    var task: SFSpeechRecognitionTask?
    var cycle = UUID()
    var stopping = false
    var waitingForFinal = false
    var segments: [String] = []
    var heardSpeech = false
    var speaking = false
    var noiseFloor = -64.0
    var voicedFrames = 0
    var quietFrames = 0
    var lastMeter = 0.0
    var meter: Timer?
    var durationLimit: DispatchWorkItem?
    var resultLimit: DispatchWorkItem?

    init(id: Int, wantsDictation: Bool) {
      self.id = id
      self.wantsDictation = wantsDictation
    }

    func text(adding tail: String = "") -> String {
      (segments + [tail]).filter { !$0.isEmpty }.joined(separator: " ")
    }
  }

  private static let maximumDuration: TimeInterval = 180
  private static let maximumBytes = 8 * 1024 * 1024
  private static let maximumTextLength = 5_000
  private static let clipDirectory: URL = {
    let directory = FileManager.default.temporaryDirectory.appendingPathComponent("aqer-voice", isDirectory: true)
    // Clips are eligible for an in-session retry only, including after a crash.
    try? FileManager.default.removeItem(at: directory)
    return directory
  }()

  private let channel: FlutterMethodChannel
  private let audioSession = AVAudioSession.sharedInstance()
  private var capture: Capture?
  private var observers: [NSObjectProtocol] = []

  init(controller: FlutterViewController) {
    channel = FlutterMethodChannel(name: "real_estate/speech", binaryMessenger: controller.binaryMessenger)
    super.init()
    channel.setMethodCallHandler { [weak self] call, result in
      guard let self = self else { result(FlutterMethodNotImplemented); return }
      self.handle(call, result: result)
    }
    let notifications = NotificationCenter.default
    observers.append(notifications.addObserver(forName: UIApplication.didBecomeActiveNotification, object: nil, queue: .main) { [weak self] _ in
      guard let self = self, let capture = self.capture, !capture.stopping else { return }
      self.prepare(capture)
    })
    observers.append(notifications.addObserver(forName: UIApplication.willResignActiveNotification, object: nil, queue: .main) { [weak self] _ in
      guard let self = self, let capture = self.capture, capture.priorAudioSession != nil else { return }
      self.cancel(capture)
    })
    observers.append(notifications.addObserver(forName: UIApplication.didEnterBackgroundNotification, object: nil, queue: .main) { [weak self] _ in
      guard let self = self, let capture = self.capture else { return }
      self.cancel(capture)
    })
    observers.append(notifications.addObserver(forName: AVAudioSession.interruptionNotification, object: audioSession, queue: .main) { [weak self] notification in
      let type = notification.userInfo?[AVAudioSessionInterruptionTypeKey] as? UInt
      guard type == AVAudioSession.InterruptionType.began.rawValue,
            let self = self, let capture = self.capture, capture.priorAudioSession != nil else { return }
      self.cancel(capture)
    })
  }

  deinit {
    for observer in observers { NotificationCenter.default.removeObserver(observer) }
    channel.setMethodCallHandler(nil)
    if let capture = capture { release(capture) }
  }

  private func handle(_ call: FlutterMethodCall, result: @escaping FlutterResult) {
    guard let arguments = call.arguments as? [String: Any], let id = arguments["id"] as? Int else {
      result(FlutterError(code: "SPEECH_REQUEST", message: "Missing recording identifier.", details: nil))
      return
    }
    switch call.method {
    case "start":
      guard capture == nil else {
        result(FlutterError(code: "SPEECH_BUSY", message: "Recording already active.", details: nil))
        return
      }
      let session = Capture(id: id, wantsDictation: arguments["mode"] as? String == "dictation")
      capture = session
      result(nil)
      prepare(session)
    case "stop", "cancel", "release":
      if let capture = capture, capture.id == id {
        switch call.method {
        case "stop": stop(capture)
        case "cancel": cancel(capture)
        default: release(capture)
        }
      }
      result(nil)
    default:
      result(FlutterMethodNotImplemented)
    }
  }

  private func prepare(_ capture: Capture) {
    guard self.capture === capture, !capture.permissionPending,
          capture.priorAudioSession == nil, !capture.stopping,
          UIApplication.shared.applicationState == .active else { return }
    guard Bundle.main.object(forInfoDictionaryKey: "NSMicrophoneUsageDescription") != nil else {
      fail(capture, code: "SPEECH_UNAVAILABLE")
      return
    }
    switch microphonePermission {
    case .denied:
      fail(capture, code: "SPEECH_PERMISSION_PERMANENT")
      return
    case .undetermined:
      requestPermission(capture) { completion in
        if #available(iOS 17.0, *) {
          AVAudioApplication.requestRecordPermission(completionHandler: completion)
        } else {
          self.audioSession.requestRecordPermission(completion)
        }
      }
      return
    case .granted:
      break
    }

    let arabicLocales = capture.wantsDictation ? Self.arabicLocales() : []
    var recognizer: SFSpeechRecognizer?
    if !arabicLocales.isEmpty, Bundle.main.object(forInfoDictionaryKey: "NSSpeechRecognitionUsageDescription") != nil {
      switch SFSpeechRecognizer.authorizationStatus() {
      case .notDetermined:
        capture.permissionPending = true
        SFSpeechRecognizer.requestAuthorization { [weak self, weak capture] _ in
          DispatchQueue.main.async {
            guard let self = self, let capture = capture, self.capture === capture else { return }
            capture.permissionPending = false
            self.prepare(capture)
          }
        }
        return
      case .authorized:
        recognizer = arabicLocales.lazy.compactMap { SFSpeechRecognizer(locale: $0) }.first { $0.isAvailable }
      default:
        break
      }
    }

    capture.priorAudioSession = (audioSession.category, audioSession.mode, audioSession.categoryOptions)
    do {
      try audioSession.setCategory(.record, mode: .measurement, options: [])
      try audioSession.setActive(true)
    } catch {
      fail(capture, code: "SPEECH_AUDIO_FOCUS")
      return
    }
    let durationLimit = DispatchWorkItem { [weak self, weak capture] in
      guard let self = self, let capture = capture, self.capture === capture, !capture.stopping else { return }
      self.fail(capture, code: "SPEECH_TOO_LONG")
    }
    capture.durationLimit = durationLimit
    DispatchQueue.main.asyncAfter(deadline: .now() + Self.maximumDuration, execute: durationLimit)
    if let recognizer = recognizer {
      capture.recognizer = recognizer
      emit(capture, type: "mode", ["code": "dictation"])
      beginLiveSegment(capture, recognizer: recognizer)
    } else {
      beginClip(capture)
    }
  }

  private var microphonePermission: MicrophonePermission {
    if #available(iOS 17.0, *) {
      switch AVAudioApplication.shared.recordPermission {
      case .granted: return .granted
      case .undetermined: return .undetermined
      default: return .denied
      }
    }
    switch audioSession.recordPermission {
    case .granted: return .granted
    case .undetermined: return .undetermined
    default: return .denied
    }
  }

  private func requestPermission(_ capture: Capture, request: (@escaping (Bool) -> Void) -> Void) {
    capture.permissionPending = true
    request { [weak self, weak capture] granted in
      DispatchQueue.main.async {
        guard let self = self, let capture = capture, self.capture === capture else { return }
        capture.permissionPending = false
        if granted { self.prepare(capture) } else { self.fail(capture, code: "SPEECH_PERMISSION") }
      }
    }
  }

  private static func arabicLocales() -> [Locale] {
    let available = SFSpeechRecognizer.supportedLocales().filter { $0.languageCode == "ar" }
    let preferred = ["ar-ye", "ar-sa", "ar-eg"]
    func rank(_ locale: Locale) -> Int {
      let identifier = locale.identifier.replacingOccurrences(of: "_", with: "-").lowercased()
      return preferred.firstIndex(of: identifier) ?? preferred.count
    }
    return available.sorted { (rank($0), $0.identifier) < (rank($1), $1.identifier) }
  }

  private func beginLiveSegment(_ capture: Capture, recognizer: SFSpeechRecognizer) {
    let engine = AVAudioEngine()
    let input = engine.inputNode
    let format = input.outputFormat(forBus: 0)
    guard format.channelCount > 0, format.sampleRate > 0 else {
      fail(capture, code: "SPEECH_UNAVAILABLE")
      return
    }
    let request = SFSpeechAudioBufferRecognitionRequest()
    request.shouldReportPartialResults = true
    request.taskHint = .dictation
    if recognizer.supportsOnDeviceRecognition { request.requiresOnDeviceRecognition = true }
    let cycle = capture.cycle
    capture.heardSpeech = false
    capture.speaking = false
    capture.voicedFrames = 0
    capture.quietFrames = 0
    capture.lastMeter = 0
    capture.request = request
    capture.engine = engine
    capture.task = recognizer.recognitionTask(with: request) { [weak self, weak capture] result, error in
      DispatchQueue.main.async {
        guard let self = self, let capture = capture, self.capture === capture, capture.cycle == cycle else { return }
        self.receive(capture, result: result, error: error)
      }
    }
    input.installTap(onBus: 0, bufferSize: 4096, format: format) { [weak self, weak capture] buffer, _ in
      request.append(buffer)
      let decibels = Self.decibels(buffer)
      DispatchQueue.main.async {
        guard let self = self, let capture = capture, self.capture === capture, capture.cycle == cycle,
              !capture.waitingForFinal else { return }
        self.updateLevel(capture, decibels: decibels, live: true)
      }
    }
    do {
      engine.prepare()
      try engine.start()
    } catch {
      fail(capture, code: "SPEECH_UNAVAILABLE")
      return
    }
    emit(capture, type: "ready")
  }

  private func receive(_ capture: Capture, result: SFSpeechRecognitionResult?, error: Error?) {
    if let result = result {
      let text = result.bestTranscription.formattedString.trimmingCharacters(in: .whitespacesAndNewlines)
      guard capture.text(adding: text).utf16.count <= Self.maximumTextLength else {
        fail(capture, code: "SPEECH_TOO_LONG")
        return
      }
      if result.isFinal {
        guard !text.isEmpty || !capture.heardSpeech else {
          fail(capture, code: "SPEECH_NO_MATCH")
          return
        }
        if !text.isEmpty { capture.segments.append(text) }
        completeLiveSegment(capture)
        return
      }
      if !text.isEmpty {
        capture.heardSpeech = true
        if !capture.speaking && !capture.waitingForFinal {
          capture.speaking = true
          capture.quietFrames = 0
          emit(capture, type: "speech_start")
        }
      }
      if !capture.stopping { emit(capture, type: "partial", ["text": capture.text(adding: text)]) }
    }
    guard let error = error else { return }
    if !capture.heardSpeech && capture.stopping {
      completeLiveSegment(capture)
    } else if capture.lastMeter == 0 && !capture.heardSpeech && capture.segments.isEmpty {
      // A recognizer unavailable before any speech can switch to the whole-clip path.
      clearRecognition(capture)
      capture.recognizer = nil
      beginClip(capture)
    } else {
      let code = (error as NSError).domain == NSURLErrorDomain ? "SPEECH_NETWORK" : "SPEECH_UNAVAILABLE"
      fail(capture, code: code)
    }
  }

  private func completeLiveSegment(_ capture: Capture) {
    let alreadyEnded = capture.waitingForFinal
    let heardSpeech = capture.heardSpeech
    clearRecognition(capture)
    if capture.stopping {
      completeDictation(capture)
      return
    }
    if heardSpeech && !alreadyEnded { emit(capture, type: "speech_end") }
    emit(capture, type: "segment", ["text": capture.text()])
    guard let recognizer = capture.recognizer, recognizer.isAvailable else {
      fail(capture, code: "SPEECH_UNAVAILABLE")
      return
    }
    beginLiveSegment(capture, recognizer: recognizer)
  }

  private func requestFinalSegment(_ capture: Capture) {
    guard !capture.waitingForFinal, let request = capture.request else { return }
    capture.waitingForFinal = true
    stopLiveInput(capture)
    request.endAudio()
    let timeout = DispatchWorkItem { [weak self, weak capture] in
      guard let self = self, let capture = capture, self.capture === capture, capture.waitingForFinal else { return }
      self.fail(capture, code: "SPEECH_RESULT_TIMEOUT")
    }
    capture.resultLimit = timeout
    DispatchQueue.main.asyncAfter(deadline: .now() + 12, execute: timeout)
  }

  private func completeDictation(_ capture: Capture) {
    let text = capture.text()
    if text.isEmpty {
      fail(capture, code: "SPEECH_NO_MATCH")
      return
    }
    restoreAudioSession(capture)
    emit(capture, type: "final", ["text": text, "complete": true])
    release(capture)
  }

  private func beginClip(_ capture: Capture) {
    do {
      let directory = Self.clipDirectory
      try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true, attributes: [.protectionKey: FileProtectionType.complete])
      let file = directory.appendingPathComponent(UUID().uuidString).appendingPathExtension("m4a")
      capture.clip = file
      let recorder = try AVAudioRecorder(url: file, settings: [
        AVFormatIDKey: Int(kAudioFormatMPEG4AAC),
        AVSampleRateKey: 16_000,
        AVNumberOfChannelsKey: 1,
        AVEncoderBitRateKey: 64_000,
      ])
      capture.recorder = recorder
      recorder.delegate = self
      recorder.isMeteringEnabled = true
      guard recorder.prepareToRecord() else {
        fail(capture, code: "SPEECH_UNAVAILABLE")
        return
      }
      try FileManager.default.setAttributes([.protectionKey: FileProtectionType.complete], ofItemAtPath: file.path)
      guard recorder.record(forDuration: Self.maximumDuration) else {
        fail(capture, code: "SPEECH_UNAVAILABLE")
        return
      }
      capture.voicedFrames = 0
      capture.quietFrames = 0
      capture.speaking = false
      capture.lastMeter = 0
      emit(capture, type: "mode", ["code": "clip"])
      emit(capture, type: "ready")
      let timer = Timer(timeInterval: 0.12, repeats: true) { [weak self, weak capture, weak recorder] _ in
        guard let self = self, let capture = capture, self.capture === capture,
              let recorder = recorder, capture.recorder === recorder else { return }
        recorder.updateMeters()
        self.updateLevel(capture, decibels: Double(recorder.averagePower(forChannel: 0)), live: false)
      }
      capture.meter = timer
      RunLoop.main.add(timer, forMode: .common)
    } catch {
      fail(capture, code: "SPEECH_UNAVAILABLE")
    }
  }

  func audioRecorderDidFinishRecording(_ recorder: AVAudioRecorder, successfully flag: Bool) {
    guard let capture = capture, capture.recorder === recorder, !capture.stopping else { return }
    fail(capture, code: flag ? "SPEECH_TOO_LONG" : "SPEECH_UNAVAILABLE")
  }

  func audioRecorderEncodeErrorDidOccur(_ recorder: AVAudioRecorder, error: Error?) {
    guard let capture = capture, capture.recorder === recorder else { return }
    fail(capture, code: "SPEECH_UNAVAILABLE")
  }

  private static func decibels(_ buffer: AVAudioPCMBuffer) -> Double {
    guard let signal = buffer.floatChannelData?[0], buffer.frameLength > 0 else { return -80 }
    var sum = 0.0
    var count = 0
    for index in stride(from: 0, to: Int(buffer.frameLength), by: 16) {
      let sample = Double(signal[index * buffer.stride])
      sum += sample * sample
      count += 1
    }
    return 10 * log10(max(sum / Double(count), 0.000_000_01))
  }

  private func updateLevel(_ capture: Capture, decibels: Double, live: Bool) {
    let now = ProcessInfo.processInfo.systemUptime
    guard !capture.stopping, now - capture.lastMeter >= 0.10 else { return }
    capture.lastMeter = now
    emit(capture, type: "level", ["level": max(0, min(1, (decibels + 60) / 60))])
    let voiced = decibels > max(-48, capture.noiseFloor + 12)
    if voiced {
      capture.quietFrames = 0
      capture.voicedFrames += 1
      if !capture.speaking && capture.voicedFrames >= 2 {
        capture.speaking = true
        capture.heardSpeech = true
        emit(capture, type: "speech_start")
      }
    } else {
      capture.voicedFrames = 0
      capture.quietFrames += 1
      if !capture.speaking { capture.noiseFloor = max(-80, min(-40, 0.9 * capture.noiseFloor + 0.1 * decibels)) }
      if capture.speaking && capture.quietFrames >= (live ? 7 : 4) {
        capture.speaking = false
        if live { requestFinalSegment(capture) }
        emit(capture, type: "speech_end")
      }
    }
  }

  private func stop(_ capture: Capture) {
    guard !capture.stopping else { return }
    capture.stopping = true
    capture.durationLimit?.cancel()
    if capture.recognizer != nil {
      requestFinalSegment(capture)
      return
    }
    guard let recorder = capture.recorder, let file = capture.clip else {
      cancel(capture)
      return
    }
    capture.meter?.invalidate()
    capture.meter = nil
    capture.recorder = nil
    recorder.delegate = nil
    recorder.stop()
    restoreAudioSession(capture)
    let size = (try? file.resourceValues(forKeys: [.fileSizeKey]).fileSize) ?? 0
    if size > Self.maximumBytes { fail(capture, code: "SPEECH_TOO_LARGE") }
    else if size < 512 { fail(capture, code: "SPEECH_NO_MATCH") }
    else { emit(capture, type: "recorded", ["path": file.path]) }
  }

  private func emit(_ capture: Capture, type: String, _ values: [String: Any] = [:]) {
    guard self.capture === capture else { return }
    var event = values
    event["id"] = capture.id
    event["type"] = type
    channel.invokeMethod("event", arguments: event)
  }

  private func fail(_ capture: Capture, code: String) {
    emit(capture, type: "error", ["code": code])
    release(capture)
  }

  private func cancel(_ capture: Capture) {
    emit(capture, type: "cancelled")
    release(capture)
  }

  private func stopLiveInput(_ capture: Capture) {
    guard let engine = capture.engine else { return }
    capture.engine = nil
    engine.stop()
    engine.inputNode.removeTap(onBus: 0)
  }

  private func clearRecognition(_ capture: Capture) {
    capture.cycle = UUID()
    capture.resultLimit?.cancel()
    capture.resultLimit = nil
    capture.waitingForFinal = false
    stopLiveInput(capture)
    capture.task?.cancel()
    capture.task = nil
    capture.request = nil
  }

  private func restoreAudioSession(_ capture: Capture) {
    guard let (category, mode, options) = capture.priorAudioSession else { return }
    capture.priorAudioSession = nil
    try? audioSession.setActive(false, options: .notifyOthersOnDeactivation)
    try? audioSession.setCategory(category, mode: mode, options: options)
  }

  private func release(_ capture: Capture) {
    guard self.capture === capture else { return }
    self.capture = nil
    capture.durationLimit?.cancel()
    capture.meter?.invalidate()
    clearRecognition(capture)
    capture.recorder?.delegate = nil
    capture.recorder?.stop()
    restoreAudioSession(capture)
    if let file = capture.clip { try? FileManager.default.removeItem(at: file) }
  }
}
