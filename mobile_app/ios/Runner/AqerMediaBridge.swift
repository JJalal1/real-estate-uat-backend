import AVFoundation
import AVKit
import CoreGraphics
import Flutter
import ImageIO
import MLKitImageLabeling
import MLKitVision
import PhotosUI
import UIKit
import UniformTypeIdentifiers

final class AqerMediaBridge: NSObject, PHPickerViewControllerDelegate,
  UIDocumentPickerDelegate, UIImagePickerControllerDelegate, UINavigationControllerDelegate {
  private static let maxImages = 12
  private nonisolated static let evidenceLimit = 8 * 1024 * 1024
  private weak var controller: FlutterViewController?
  private let channel: FlutterMethodChannel
  private let queue = DispatchQueue(label: "real_estate.media")
  private var pickerResult: FlutterResult?
  private var pickingEvidence = false
  private lazy var imageLabeler: ImageLabeler = {
    let options = ImageLabelerOptions()
    options.confidenceThreshold = 0.45
    return ImageLabeler.imageLabeler(options: options)
  }()

  private enum MediaError: Error {
    case unreadable
    case unsupported
    case tooLarge
  }

  init(controller: FlutterViewController) {
    self.controller = controller
    channel = FlutterMethodChannel(name: "real_estate/media", binaryMessenger: controller.binaryMessenger)
    super.init()
    channel.setMethodCallHandler { [weak self] call, result in
      guard let self = self else {
        result(FlutterError(code: "MEDIA_UNAVAILABLE", message: nil, details: nil))
        return
      }
      self.handle(call, result: result)
    }
  }

  private func handle(_ call: FlutterMethodCall, result: @escaping FlutterResult) {
    let arguments = (call.arguments as? [String: Any]) ?? [:]
    switch call.method {
    case "pickImages", "pickSupportEvidence", "takePhoto":
      guard pickerResult == nil else {
        result(FlutterError(code: "PICKER_BUSY", message: nil, details: nil))
        return
      }
      pickerResult = result
      switch call.method {
      case "pickImages":
        showPhotos(evidence: false)
      case "pickSupportEvidence":
        showEvidenceOptions()
      default:
        showCamera()
      }
    case "renderSupportPdf":
      let page = (arguments["page"] as? Int) ?? 0
      renderPdf(path: arguments["path"] as? String, page: page, result: result)
    case "labelListingPhoto":
      labelPhoto(path: arguments["path"] as? String, result: result)
    case "clearTemporaryFiles":
      queue.async {
        if let root = try? Self.cacheRoot() {
          for path in arguments["paths"] as? [String] ?? [] {
            if let file = Self.privateFile(path, under: root) {
              try? FileManager.default.removeItem(at: file)
            }
          }
        }
        Self.reply(result, value: nil)
      }
    default:
      result(FlutterMethodNotImplemented)
    }
  }

  private func presentPicker(_ picker: UIViewController) {
    guard let controller = controller, controller.viewIfLoaded?.window != nil,
          controller.presentedViewController == nil else {
      finishPicker(FlutterError(code: "PICKER_UNAVAILABLE", message: nil, details: nil))
      return
    }
    controller.present(picker, animated: true)
  }

  private func finishPicker(_ value: Any?) {
    let callback = pickerResult
    pickerResult = nil
    callback?(value)
  }

  private func showEvidenceOptions() {
    let alert = UIAlertController(title: "إرفاق دليل", message: nil, preferredStyle: .alert)
    alert.addAction(UIAlertAction(title: "الصور", style: .default) { [weak self, weak alert] _ in
      self?.afterAlert(alert) { [weak self] in self?.showPhotos(evidence: true) }
    })
    alert.addAction(UIAlertAction(title: "الملفات", style: .default) { [weak self, weak alert] _ in
      self?.afterAlert(alert) { [weak self] in self?.showDocuments() }
    })
    alert.addAction(UIAlertAction(title: "إلغاء", style: .cancel) { [weak self] _ in
      self?.finishPicker(nil)
    })
    presentPicker(alert)
  }

  private func afterAlert(_ alert: UIAlertController?, open: @escaping () -> Void) {
    DispatchQueue.main.async { [weak alert] in
      if let coordinator = alert?.transitionCoordinator,
         coordinator.animate(alongsideTransition: nil, completion: { _ in open() }) {
        return
      }
      if let alert = alert, alert.presentingViewController != nil {
        alert.dismiss(animated: true, completion: open)
      } else {
        open()
      }
    }
  }

  private func showPhotos(evidence: Bool) {
    pickingEvidence = evidence
    var config = PHPickerConfiguration()
    config.filter = .images
    config.selectionLimit = evidence ? 1 : Self.maxImages
    config.selection = .ordered
    config.preferredAssetRepresentationMode = .current
    let picker = PHPickerViewController(configuration: config)
    picker.delegate = self
    picker.modalPresentationStyle = .fullScreen
    presentPicker(picker)
  }

  private func showDocuments() {
    let picker = UIDocumentPickerViewController(forOpeningContentTypes: [.pdf, .jpeg, .png, .webP], asCopy: true)
    picker.delegate = self
    picker.modalPresentationStyle = .fullScreen
    presentPicker(picker)
  }

  func picker(_ picker: PHPickerViewController, didFinishPicking results: [PHPickerResult]) {
    let evidence = pickingEvidence
    picker.dismiss(animated: true) {
      if results.isEmpty {
        self.finishPicker(evidence ? nil : [String]())
        return
      }
      let providers = Array(results.prefix(evidence ? 1 : Self.maxImages).map(\.itemProvider))
      self.copyPhotos(providers, evidence: evidence, paths: [])
    }
  }

  private func copyPhotos(_ providers: [NSItemProvider], evidence: Bool, paths: [String]) {
    let index = paths.count
    guard index < providers.count else {
      if evidence {
        finishPicker(paths.first)
      } else {
        finishPicker(paths)
      }
      return
    }
    let provider = providers[index]
    let type = provider.registeredTypeIdentifiers.first {
      UTType($0)?.conforms(to: .image) == true
    } ?? UTType.image.identifier

    provider.loadFileRepresentation(forTypeIdentifier: type) { [weak self] file, _ in
      // The item provider removes its copy when this callback returns.
      guard let self = self else { return }
      do {
        guard let file = file else { throw MediaError.unreadable }
        let path = try Self.copyImage(file, evidence: evidence)
        DispatchQueue.main.async {
          self.copyPhotos(providers, evidence: evidence, paths: paths + [path])
        }
      } catch {
        for path in paths {
          try? FileManager.default.removeItem(atPath: path)
        }
        DispatchQueue.main.async {
          self.finishPicker(FlutterError(code: "PICKER_COPY_FAILED", message: nil, details: nil))
        }
      }
    }
  }

  func documentPicker(_ controller: UIDocumentPickerViewController, didPickDocumentsAt urls: [URL]) {
    guard let source = urls.first else {
      finishPicker(nil)
      return
    }
    queue.async {
      let scoped = source.startAccessingSecurityScopedResource()
      defer { if scoped { source.stopAccessingSecurityScopedResource() } }
      let value: Any
      do {
        try Self.checkEvidenceSize(source)
        if source.pathExtension.lowercased() == "pdf", CGPDFDocument(source as CFURL) != nil {
          value = try Self.copyFile(source, fileExtension: "pdf")
        } else {
          value = try Self.copyImage(source, evidence: true)
        }
      } catch {
        value = FlutterError(code: "PICKER_COPY_FAILED", message: nil, details: nil)
      }
      DispatchQueue.main.async { self.finishPicker(value) }
    }
  }

  func documentPickerWasCancelled(_ controller: UIDocumentPickerViewController) {
    finishPicker(nil)
  }

  private func showCamera() {
    guard UIImagePickerController.isSourceTypeAvailable(.camera) else {
      finishPicker(FlutterError(code: "CAMERA_UNAVAILABLE", message: nil, details: nil))
      return
    }
    let open: (Bool) -> Void = { [weak self] granted in
      DispatchQueue.main.async {
        guard let self = self else { return }
        guard granted else {
          self.finishPicker(FlutterError(code: "CAMERA_PERMISSION_DENIED", message: nil, details: nil))
          return
        }
        let picker = UIImagePickerController()
        picker.sourceType = .camera
        picker.mediaTypes = [UTType.image.identifier]
        picker.delegate = self
        picker.modalPresentationStyle = .fullScreen
        self.presentPicker(picker)
      }
    }
    switch AVCaptureDevice.authorizationStatus(for: .video) {
    case .authorized:
      open(true)
    case .notDetermined:
      AVCaptureDevice.requestAccess(for: .video, completionHandler: open)
    default:
      open(false)
    }
  }

  func imagePickerControllerDidCancel(_ picker: UIImagePickerController) {
    picker.dismiss(animated: true) { self.finishPicker(nil) }
  }

  func imagePickerController(_ picker: UIImagePickerController,
                             didFinishPickingMediaWithInfo info: [UIImagePickerController.InfoKey: Any]) {
    let image = info[.originalImage] as? UIImage
    picker.dismiss(animated: true) {
      guard let image = image else { self.finishPicker(nil); return }
      self.queue.async {
        let value: Any
        do {
          let maximumPointSize: CGFloat = 2560
          let scale = min(1, maximumPointSize / max(image.size.width, image.size.height))
          let dimensions = CGSize(width: image.size.width * scale, height: image.size.height * scale)
          guard dimensions.width.isFinite, dimensions.height.isFinite,
                dimensions.width >= 1, dimensions.height >= 1 else { throw MediaError.unreadable }
          let format = UIGraphicsImageRendererFormat()
          format.scale = 1
          format.opaque = true
          let data = UIGraphicsImageRenderer(size: dimensions, format: format).jpegData(withCompressionQuality: 0.9) { _ in
            image.draw(in: CGRect(origin: .zero, size: dimensions))
          }
          guard !data.isEmpty else { throw MediaError.unreadable }
          let target = try Self.destination(fileExtension: "jpg", prefix: "selfie")
          try data.write(to: target, options: [.atomic, .completeFileProtection])
          value = target.path
        } catch {
          value = FlutterError(code: "CAMERA_FILE_FAILED", message: nil, details: nil)
        }
        DispatchQueue.main.async { self.finishPicker(value) }
      }
    }
  }

  private func renderPdf(path: String?, page: Int, result: @escaping FlutterResult) {
    queue.async {
      let failure = FlutterError(code: "PDF_PREVIEW_FAILED", message: nil, details: nil)
      guard let path = path, let root = try? Self.cacheRoot(),
            let file = Self.privateFile(path, under: root),
            file.deletingLastPathComponent().path == root.path,
            file.lastPathComponent.hasPrefix("support-preview-"),
            file.pathExtension == "pdf",
            let document = CGPDFDocument(file as CFURL), page >= 0, page < document.numberOfPages,
            let source = document.page(at: page + 1) else {
        Self.reply(result, value: failure)
        return
      }

      let box = source.getBoxRect(.cropBox)
      let rotated = source.rotationAngle % 180 != 0
      let width = rotated ? box.height : box.width
      let height = rotated ? box.width : box.height
      guard width.isFinite, height.isFinite, width > 0, height > 0 else {
        Self.reply(result, value: failure)
        return
      }
      let scale = min(1000 / width, 1600 / height)
      guard scale.isFinite, scale > 0 else {
        Self.reply(result, value: failure)
        return
      }
      let size = CGSize(width: max(1, (width * scale).rounded(.down)), height: max(1, (height * scale).rounded(.down)))
      let bounds = CGRect(origin: .zero, size: size)
      let format = UIGraphicsImageRendererFormat()
      format.scale = 1
      format.opaque = true
      let bytes = UIGraphicsImageRenderer(size: size, format: format).pngData { renderer in
        let context = renderer.cgContext
        context.setFillColor(CGColor(gray: 1, alpha: 1))
        context.fill(bounds)
        context.translateBy(x: 0, y: size.height)
        context.scaleBy(x: 1, y: -1)
        context.concatenate(source.getDrawingTransform(.cropBox, rect: bounds, rotate: 0, preserveAspectRatio: true))
        context.drawPDFPage(source)
      }
      Self.reply(result, value: ["pages": document.numberOfPages, "bytes": FlutterStandardTypedData(bytes: bytes)])
    }
  }

  private func labelPhoto(path: String?, result: @escaping FlutterResult) {
    let labeler = imageLabeler
    queue.async {
      let recovery = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)
        .first?.appendingPathComponent("listing_recovery", isDirectory: true)
      let roots = [try? Self.cacheRoot(), recovery].compactMap { $0 }
      guard let path = path,
            let file = roots.compactMap({ Self.privateFile(path, under: $0) }).first,
            (try? Self.checkEvidenceSize(file)) != nil,
            let image = Self.thumbnail(file, limit: 768) else {
        Self.reply(result, value: FlutterError(code: "LISTING_PHOTO_UNREADABLE", message: nil, details: nil))
        return
      }
      let vision = VisionImage(image: UIImage(cgImage: image))
      do {
        let labels = try labeler.results(in: vision)
        let scores = labels.reduce(into: [String: Double]()) { scores, label in
          let key = label.text.lowercased(with: Locale(identifier: "en_US_POSIX"))
          scores[key] = max(scores[key] ?? 0, Double(label.confidence))
        }
        Self.reply(result, value: scores)
      } catch {
        Self.reply(result, value: FlutterError(code: "LISTING_PHOTO_CHECK_UNAVAILABLE", message: nil, details: nil))
      }
    }
  }

  private nonisolated static func reply(_ result: @escaping FlutterResult, value: Any?) {
    DispatchQueue.main.async { result(value) }
  }

  private nonisolated static func cacheRoot() throws -> URL {
    let directory = try FileManager.default.url(for: .cachesDirectory, in: .userDomainMask,
                                                 appropriateFor: nil, create: true)
    return directory.appendingPathComponent("stage5_uploads", isDirectory: true)
      .standardizedFileURL.resolvingSymlinksInPath()
  }

  private nonisolated static func privateFile(_ path: String, under directory: URL) -> URL? {
    guard path.hasPrefix("/") else { return nil }
    let root = directory.standardizedFileURL.resolvingSymlinksInPath()
    let file = URL(fileURLWithPath: path).standardizedFileURL.resolvingSymlinksInPath()
    guard file.path.hasPrefix(root.path + "/"),
          (try? file.resourceValues(forKeys: [.isRegularFileKey]).isRegularFile) == true else { return nil }
    return file
  }

  private nonisolated static func destination(fileExtension: String, prefix: String = "stage5") throws -> URL {
    let directory = try cacheRoot()
    try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true)
    return directory.appendingPathComponent("\(prefix)_\(UUID().uuidString).\(fileExtension)")
  }

  private nonisolated static func checkEvidenceSize(_ file: URL) throws {
    let values = try file.resourceValues(forKeys: [.fileSizeKey, .isRegularFileKey])
    guard values.isRegularFile == true, let size = values.fileSize, size > 0 else { throw MediaError.unreadable }
    guard size <= evidenceLimit else { throw MediaError.tooLarge }
  }

  private nonisolated static func copyFile(_ source: URL, fileExtension: String) throws -> String {
    let target = try destination(fileExtension: fileExtension)
    do {
      try FileManager.default.copyItem(at: source.resolvingSymlinksInPath(), to: target)
      try FileManager.default.setAttributes([.protectionKey: FileProtectionType.complete], ofItemAtPath: target.path)
      return target.path
    } catch {
      try? FileManager.default.removeItem(at: target)
      throw error
    }
  }

  private nonisolated static func copyImage(_ file: URL, evidence: Bool) throws -> String {
    guard let image = CGImageSourceCreateWithURL(file as CFURL, nil),
          let type = CGImageSourceGetType(image),
          let format = UTType(type as String) else { throw MediaError.unreadable }
    // iPhone cameras commonly save HEIC, which the listing and evidence API
    // cannot accept. Convert only that format and retain the other originals.
    if ["public.heic", "public.heif"].contains(format.identifier) {
      return try convertToJpeg(file, evidence: evidence)
    }
    if evidence {
      guard [.jpeg, .png, .webP].contains(format) else { throw MediaError.unsupported }
      try checkEvidenceSize(file)
    }
    let fileExtension = format == .jpeg ? "jpg" : (format.preferredFilenameExtension ?? "bin")
    return try copyFile(file, fileExtension: fileExtension)
  }

  private nonisolated static func convertToJpeg(_ file: URL, evidence: Bool) throws -> String {
    guard let image = thumbnail(file, limit: 2560) else { throw MediaError.unreadable }
    let target = try destination(fileExtension: "jpg")
    do {
      guard let encoder = CGImageDestinationCreateWithURL(target as CFURL, UTType.jpeg.identifier as CFString, 1, nil)
      else { throw MediaError.unreadable }
      CGImageDestinationAddImage(encoder, image, [kCGImageDestinationLossyCompressionQuality: 0.9] as CFDictionary)
      guard CGImageDestinationFinalize(encoder) else { throw MediaError.unreadable }
      if evidence { try checkEvidenceSize(target) }
      try FileManager.default.setAttributes([.protectionKey: FileProtectionType.complete], ofItemAtPath: target.path)
      return target.path
    } catch {
      try? FileManager.default.removeItem(at: target)
      throw error
    }
  }

  private nonisolated static func thumbnail(_ file: URL, limit: Int) -> CGImage? {
    guard let source = CGImageSourceCreateWithURL(file as CFURL, [kCGImageSourceShouldCache: false] as CFDictionary)
    else { return nil }
    return CGImageSourceCreateThumbnailAtIndex(source, 0, [
      kCGImageSourceCreateThumbnailFromImageAlways: true,
      kCGImageSourceCreateThumbnailWithTransform: true,
      kCGImageSourceThumbnailMaxPixelSize: limit,
    ] as CFDictionary)
  }
}

final class AqariVideoBridge: NSObject, PHPickerViewControllerDelegate,
  UIImagePickerControllerDelegate, UINavigationControllerDelegate {
  private let channel: FlutterMethodChannel
  private weak var controller: UIViewController?
  private var pending: FlutterResult?
  private var pendingActor: Int?
  private var exporter: AVAssetExportSession?
  private var exportingActor: Int?
  private var timer: Timer?
  private static let erasureLock = NSLock()
  private static var erasedActors: Set<Int> = []
  private static let mib = 1024 * 1024
  private static let importLimit = 200 * mib
  private static let directoryLimit = 300 * mib
  private let worker = DispatchQueue(label: "aqari.video.files")

  init(controller: FlutterViewController) {
    self.controller = controller
    channel = FlutterMethodChannel(name: "real_estate/video", binaryMessenger: controller.binaryMessenger)
    super.init()
    channel.setMethodCallHandler { [weak self] call, result in self?.handle(call, result) }
  }

  deinit { exporter?.cancelExport(); timer?.invalidate(); channel.setMethodCallHandler(nil) }

  private static func wasErased(_ actor: Int) -> Bool {
    erasureLock.lock()
    defer { erasureLock.unlock() }
    return erasedActors.contains(actor)
  }

  private static func fenceErasure(_ actor: Int) {
    erasureLock.lock()
    defer { erasureLock.unlock() }
    erasedActors.insert(actor)
  }

  static func directory(_ actor: Int, create: Bool = true) throws -> URL {
    guard actor > 0 else { throw CocoaError(.fileReadNoPermission) }
    var url = try FileManager.default.url(for: .applicationSupportDirectory, in: .userDomainMask,
      appropriateFor: nil, create: create).appendingPathComponent("AqariListingVideos", isDirectory: true)
    if !create { return url.appendingPathComponent(String(actor), isDirectory: true) }
    guard !wasErased(actor) else { throw CocoaError(.fileReadNoPermission) }
    try FileManager.default.createDirectory(at: url, withIntermediateDirectories: true,
      attributes: [.protectionKey: FileProtectionType.completeUntilFirstUserAuthentication])
    var flags = URLResourceValues()
    flags.isExcludedFromBackup = true
    try url.setResourceValues(flags)
    let scope = url.appendingPathComponent(String(actor), isDirectory: true)
    try FileManager.default.createDirectory(at: scope, withIntermediateDirectories: true,
      attributes: [.protectionKey: FileProtectionType.completeUntilFirstUserAuthentication])
    return scope
  }

  static func owned(_ path: String?, _ actor: Int?) -> URL? {
    guard let path, let actor, !wasErased(actor), let folder = try? directory(actor, create: false) else { return nil }
    let url = URL(fileURLWithPath: path).resolvingSymlinksInPath()
    return url.deletingLastPathComponent().path == folder.resolvingSymlinksInPath().path &&
      FileManager.default.fileExists(atPath: url.path) ? url : nil
  }

  private func handle(_ call: FlutterMethodCall, _ result: @escaping FlutterResult) {
    let args = (call.arguments as? [String: Any]) ?? [:]
    let error = FlutterError(code: "VIDEO_UNAVAILABLE", message: nil, details: nil)
    let actor = args["actor"] as? Int
    switch call.method {
    case "pickVideo", "recordVideo":
      guard pending == nil, exporter == nil, let controller, let actor, actor > 0, !Self.wasErased(actor)
        else { result(error); return }
      if call.method == "recordVideo" {
        guard UIImagePickerController.isSourceTypeAvailable(.camera) else { result(error); return }
        let camera = AVCaptureDevice.authorizationStatus(for: .video)
        let microphone = AVCaptureDevice.authorizationStatus(for: .audio)
        guard camera != .denied, camera != .restricted, microphone != .denied, microphone != .restricted else {
          result(FlutterError(code: "VIDEO_PERMISSION_DENIED", message: nil, details: nil))
          return
        }
        let picker = UIImagePickerController()
        picker.sourceType = .camera
        picker.mediaTypes = [UTType.movie.identifier]
        picker.videoMaximumDuration = TimeInterval(args["seconds"] as? Int ?? 90)
        picker.videoQuality = .typeMedium
        picker.delegate = self
        pending = result
        pendingActor = actor
        controller.present(picker, animated: true)
      } else {
        var config = PHPickerConfiguration(photoLibrary: .shared())
        config.filter = .videos
        config.selectionLimit = 1
        config.preferredAssetRepresentationMode = .current
        let picker = PHPickerViewController(configuration: config)
        picker.delegate = self
        pending = result
        pendingActor = actor
        controller.present(picker, animated: true)
      }
    case "prepareVideo":
      guard let actor, let file = Self.owned(args["path"] as? String, actor), let start = args["start_ms"] as? Int,
            let end = args["end_ms"] as? Int, start >= 0, end > start, end - start <= 120000,
            exporter == nil else { result(error); return }
      let maxBytes = min(Self.importLimit, max(1, args["max_bytes"] as? Int ?? 50 * Self.mib))
      prepare(file, actor: actor, start: start, end: end, maxBytes: maxBytes, result: result)
    case "cancelPrepare": exporter?.cancelExport(); result(nil)
    case "deleteVideo":
      if let file = Self.owned(args["path"] as? String, actor) { try? FileManager.default.removeItem(at: file) }
      result(nil)
    case "eraseVideoDrafts":
      guard let actor, actor > 0 else { result(error); return }
      Self.fenceErasure(actor)
      if exportingActor == actor { exporter?.cancelExport() }
      worker.async {
        do {
          let scope = try Self.directory(actor, create: false)
          if FileManager.default.fileExists(atPath: scope.path) { try FileManager.default.removeItem(at: scope) }
          DispatchQueue.main.async { result(nil) }
        } catch let problem as CocoaError where problem.code == .fileNoSuchFile {
          DispatchQueue.main.async { result(nil) }
        } catch {
          DispatchQueue.main.async { result(FlutterError(code: "VIDEO_LOCAL_ERASURE_FAILED", message: nil, details: nil)) }
        }
      }
    default: result(FlutterMethodNotImplemented)
    }
  }

  func picker(_ picker: PHPickerViewController, didFinishPicking results: [PHPickerResult]) {
    picker.dismiss(animated: true)
    guard let result = pending, let actor = pendingActor else { return }
    pending = nil
    pendingActor = nil
    guard let provider = results.first?.itemProvider else { result(nil); return }
    provider.loadFileRepresentation(forTypeIdentifier: UTType.movie.identifier) { [worker] url, _ in
      // The provider URL only exists until this callback returns.
      worker.sync { Self.importClip(url, actor, result) }
    }
  }

  func imagePickerControllerDidCancel(_ picker: UIImagePickerController) {
    picker.dismiss(animated: true)
    pending?(nil)
    pending = nil
    pendingActor = nil
  }

  func imagePickerController(_ picker: UIImagePickerController, didFinishPickingMediaWithInfo info: [UIImagePickerController.InfoKey: Any]) {
    picker.dismiss(animated: true)
    guard let result = pending, let actor = pendingActor else { return }
    pending = nil
    pendingActor = nil
    let url = info[.mediaURL] as? URL
    worker.async { Self.importClip(url, actor, result) }
  }

  private static func importClip(_ url: URL?, _ actor: Int, _ result: @escaping FlutterResult) {
    let value = wasErased(actor) ? nil : url.flatMap { try? copy($0, actor) }
    DispatchQueue.main.async {
      if wasErased(actor) { result(nil) }
      else if let value { result(value) }
      else { result(FlutterError(code: "VIDEO_FILE_UNAVAILABLE", message: nil, details: nil)) }
    }
  }

  private static func copy(_ source: URL, _ actor: Int) throws -> [String: Any] {
    let fm = FileManager.default
    let dir = try directory(actor)
    let attrs = try source.resourceValues(forKeys: [.fileSizeKey])
    guard let size = attrs.fileSize, size > 0, size <= importLimit,
          (try freeSpace(dir)) >= Int64(size + 32 * mib),
          (try usedSpace(dir, pruneExpired: true)) + size <= directoryLimit
      else { throw CocoaError(.fileWriteOutOfSpace) }
    let mov = source.pathExtension.lowercased() == "mov"
    let output = dir.appendingPathComponent(UUID().uuidString + (mov ? ".mov" : ".mp4"))
    do {
      try fm.copyItem(at: source, to: output)
      guard !wasErased(actor) else { throw CocoaError(.fileReadNoPermission) }
      return try facts(output, mov ? "video/quicktime" : "video/mp4")
    } catch {
      try? fm.removeItem(at: output)
      throw error
    }
  }

  private static func usedSpace(_ dir: URL, pruneExpired: Bool = false, prunePartial: Bool = false) throws -> Int {
    let fm = FileManager.default
    let keys: Set<URLResourceKey> = [.fileSizeKey, .contentModificationDateKey]
    var bytes = 0
    let cutoff = Date().addingTimeInterval(-9 * 86400)
    for file in try fm.contentsOfDirectory(at: dir, includingPropertiesForKeys: Array(keys)) {
      let info = try file.resourceValues(forKeys: keys)
      let expired = pruneExpired && info.contentModificationDate.map { $0 < cutoff } == true
      if expired || (prunePartial && file.lastPathComponent.hasSuffix(".partial.mp4")) {
        if (try? fm.removeItem(at: file)) != nil { continue }
      }
      bytes += info.fileSize ?? 0
    }
    return bytes
  }

  private static func freeSpace(_ dir: URL) throws -> Int64 {
    try dir.resourceValues(forKeys: [.volumeAvailableCapacityForImportantUsageKey])
      .volumeAvailableCapacityForImportantUsage ?? 0
  }

  private static func facts(_ file: URL, _ mime: String) throws -> [String: Any] {
    let asset = AVURLAsset(url: file)
    guard let track = asset.tracks(withMediaType: .video).first, asset.duration.seconds.isFinite,
        asset.duration.seconds > 0,
        let bytes = try file.resourceValues(forKeys: [.fileSizeKey]).fileSize else { throw CocoaError(.fileReadCorruptFile) }
    let size = track.naturalSize.applying(track.preferredTransform)
    guard size.width.isFinite, size.height.isFinite, abs(size.width) >= 16,
      abs(size.height) >= 16, max(abs(size.width), abs(size.height)) <= 3840
      else { throw CocoaError(.fileReadCorruptFile) }
    return ["path":file.path, "mime":mime, "bytes":bytes, "duration_ms":Int(asset.duration.seconds * 1000),
      "width":Int(abs(size.width)), "height":Int(abs(size.height))]
  }

  private func prepare(_ input: URL, actor: Int, start: Int, end: Int, maxBytes: Int, result: @escaping FlutterResult) {
    let problem = FlutterError(code: "VIDEO_PREPARE_FAILED", message: nil, details: nil)
    do {
      let dir = try Self.directory(actor)
      let asset = AVURLAsset(url: input)
      guard (try Self.freeSpace(dir)) >= Int64(80 * Self.mib),
        (try Self.usedSpace(dir, prunePartial: true)) + maxBytes <= Self.directoryLimit,
        let track = asset.tracks(withMediaType: .video).first,
        let session = AVAssetExportSession(asset: asset, presetName: AVAssetExportPreset1280x720)
        else { result(problem); return }
      let rotated = CGRect(origin: .zero, size: track.naturalSize).applying(track.preferredTransform)
      let size = rotated.size
      guard size.width > 0, size.height > 0, asset.duration.seconds.isFinite else { result(problem); return }
      let landscape = size.width >= size.height
      let scale = min(1, min((landscape ? 1280 : 720) / size.width, (landscape ? 720 : 1280) / size.height))
      let composition = AVMutableVideoComposition()
      composition.renderSize = CGSize(width: floor(size.width * scale / 2) * 2, height: floor(size.height * scale / 2) * 2)
      let frameRate = track.nominalFrameRate
      composition.frameDuration = CMTime(value: 1,
        timescale: frameRate.isFinite && frameRate >= 1 ? Int32(min(30, frameRate)) : 24)
      let layer = AVMutableVideoCompositionLayerInstruction(assetTrack: track)
      var transform = track.preferredTransform
      transform.tx -= rotated.minX
      transform.ty -= rotated.minY
      layer.setTransform(transform.concatenating(CGAffineTransform(scaleX: scale, y: scale)), at: .zero)
      let instruction = AVMutableVideoCompositionInstruction()
      instruction.timeRange = CMTimeRange(start: .zero, duration: asset.duration)
      instruction.layerInstructions = [layer]
      composition.instructions = [instruction]
      session.videoComposition = composition
      let lower = CMTime(value: Int64(start), timescale: 1000)
      let upper = CMTimeMinimum(CMTime(value: Int64(end), timescale: 1000), asset.duration)
      guard upper > lower else { result(problem); return }
      session.timeRange = CMTimeRange(start: lower, end: upper)
      let output = dir.appendingPathComponent(UUID().uuidString + ".mp4")
      let temporary = output.deletingPathExtension().appendingPathExtension("partial.mp4")
      session.outputURL = temporary
      session.outputFileType = .mp4
      session.shouldOptimizeForNetworkUse = true
      session.metadata = []
      exporter = session
      exportingActor = actor
      timer = Timer.scheduledTimer(withTimeInterval: 0.25, repeats: true) { [weak self, weak session] _ in
        if let session { self?.channel.invokeMethod("progress", arguments: session.progress) }
      }
      session.exportAsynchronously { [weak self, worker] in
        worker.async {
          var data: [String: Any]?
          let fm = FileManager.default
          if !Self.wasErased(actor), session.status == .completed,
            let actual = try? temporary.resourceValues(forKeys: [.fileSizeKey]).fileSize, actual <= maxBytes,
            (try? fm.moveItem(at: temporary, to: output)) != nil {
            data = try? Self.facts(output, "video/mp4")
          }
          if data == nil { try? fm.removeItem(at: output) }
          try? fm.removeItem(at: temporary)
          let prepared = data
          DispatchQueue.main.async {
            self?.timer?.invalidate()
            self?.timer = nil
            self?.exporter = nil
            self?.exportingActor = nil
            if Self.wasErased(actor) { result(nil) }
            else if let prepared { result(prepared) }
            else { result(problem) }
          }
        }
      }
    } catch { result(problem) }
  }
}

final class AqariVideoViewFactory: NSObject, FlutterPlatformViewFactory {
  private let messenger: FlutterBinaryMessenger
  init(messenger: FlutterBinaryMessenger) { self.messenger = messenger; super.init() }

  func createArgsCodec() -> FlutterMessageCodec & NSObjectProtocol { FlutterStandardMessageCodec.sharedInstance() }
  func create(withFrame frame: CGRect, viewIdentifier viewId: Int64, arguments args: Any?) -> FlutterPlatformView {
    AqariVideoPlatformView(frame: frame, values: args as? [String: Any] ?? [:], messenger: messenger)
  }
}

// AVPlayer loads a local custom scheme through this delegate. Authorization and
// the scoped Laravel preview cookie are applied to the HTTPS ranges in Dart.
private final class AqariPrivateVideoLoader: NSObject, AVAssetResourceLoaderDelegate {
  private let channel: FlutterMethodChannel
  private let size: Int64
  private var sequence: Int64 = 0
  private var reads: [ObjectIdentifier: Int64] = [:]
  private var closed = false

  init(messenger: FlutterBinaryMessenger, id: Int64, size: Int64) {
    self.size = size
    channel = FlutterMethodChannel(name: "aqari/private-video/\(id)", binaryMessenger: messenger)
    super.init()
  }

  func resourceLoader(_ loader: AVAssetResourceLoader,
                      shouldWaitForLoadingOfRequestedResource request: AVAssetResourceLoadingRequest) -> Bool {
    guard !closed else { return false }
    if let info = request.contentInformationRequest {
      info.contentType = UTType.mpeg4Movie.identifier
      info.contentLength = size
      info.isByteRangeAccessSupported = true
    }
    guard let data = request.dataRequest else { request.finishLoading(); return true }
    let start = max(data.requestedOffset, data.currentOffset)
    guard start >= 0, start <= size, data.requestedOffset >= 0,
          data.requestedOffset <= size else { fail(request); return true }
    let end = data.requestsAllDataToEndOfResource ? size : data.requestedOffset +
      min(Int64(data.requestedLength), size - data.requestedOffset)
    read(request, data: data, offset: start, end: end)
    return true
  }

  private func read(_ request: AVAssetResourceLoadingRequest, data: AVAssetResourceLoadingDataRequest,
                    offset: Int64, end: Int64) {
    if closed { fail(request); return }
    if offset >= end { request.finishLoading(); return }
    let length = min(512 * 1024, end - offset)
    sequence += 1
    let id = sequence
    let key = ObjectIdentifier(request)
    reads[key] = id
    channel.invokeMethod("read", arguments: ["request": id, "offset": offset, "length": length]) { [weak self] result in
      guard let self, self.reads[key] == id, !self.closed else { return }
      self.reads.removeValue(forKey: key)
      guard let range = result as? FlutterStandardTypedData, range.data.count == Int(length) else {
        self.fail(request)
        return
      }
      data.respond(with: range.data)
      self.read(request, data: data, offset: offset + length, end: end)
    }
  }

  func resourceLoader(_ loader: AVAssetResourceLoader, didCancel request: AVAssetResourceLoadingRequest) {
    if let id = reads.removeValue(forKey: ObjectIdentifier(request)) {
      channel.invokeMethod("cancel", arguments: ["request": id])
    }
  }

  private func fail(_ request: AVAssetResourceLoadingRequest) {
    request.finishLoading(with: NSError(domain: "AqariPrivateVideo", code: 1))
  }

  func close() {
    guard !closed else { return }
    closed = true
    reads.removeAll()
    channel.invokeMethod("close", arguments: nil)
  }
}

private final class AqariVideoPlatformView: NSObject, FlutterPlatformView {
  private let container: UIView
  private let playerView = AVPlayerViewController()
  private var playbackStatus: NSKeyValueObservation?
  private var privateLoader: AqariPrivateVideoLoader?

  init(frame: CGRect, values: [String: Any], messenger: FlutterBinaryMessenger) {
    container = UIView(frame: frame)
    super.init()
    let item: AVPlayerItem
    if let id = (values["privateStream"] as? NSNumber)?.int64Value, id > 0,
       let size = (values["streamSize"] as? NSNumber)?.int64Value, size > 0,
       let url = URL(string: "aqari-video://private/clip.mp4") {
      let loader = AqariPrivateVideoLoader(messenger: messenger, id: id, size: size)
      privateLoader = loader
      let asset = AVURLAsset(url: url)
      asset.resourceLoader.setDelegate(loader, queue: .main)
      item = AVPlayerItem(asset: asset)
    } else if let local = AqariVideoBridge.owned(values["localPath"] as? String, values["actor"] as? Int) {
      item = AVPlayerItem(url: local)
    } else {
      guard let value = values["url"] as? String, let url = URL(string: value), url.scheme == "https",
        let allowed = URL(string: values["apiOrigin"] as? String ?? ""), allowed.host == url.host,
        allowed.port == url.port, url.user == nil, url.query == nil, url.fragment == nil,
        url.path.range(of: #"^/api/(listing-videos/[0-9a-fA-F-]{36}|admin/workspace/tasks/[0-9]+/reports/[0-9]+/listing/video)/(economy|standard)$"#,
            options: .regularExpression) != nil else { showPlaybackFailure(); return }
      var options: [String: Any] = [:]
      if let cookie = values["cookie"] as? String, let host = url.host,
        let path = values["cookiePath"] as? String, url.path.hasPrefix(path + "/"),
        let scoped = HTTPCookie(properties: [.name:"aqari_video_preview", .value:cookie, .domain:host, .path:path, .secure:"TRUE"]) {
        options[AVURLAssetHTTPCookiesKey] = [scoped]
      }
      item = AVPlayerItem(asset: AVURLAsset(url: url, options: options))
    }
    let parent = UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }
      .flatMap { $0.windows }.first { $0.isKeyWindow }?.rootViewController
    parent?.addChild(playerView)
    playerView.view.frame = container.bounds
    playerView.view.autoresizingMask = [.flexibleWidth, .flexibleHeight]
    container.addSubview(playerView.view)
    playerView.didMove(toParent: parent)
    let player = AVPlayer(playerItem: item)
    playerView.player = player
    let audio = UIButton(type: .system)
    audio.tintColor = .white
    audio.backgroundColor = UIColor.black.withAlphaComponent(0.6)
    audio.layer.cornerRadius = 22
    audio.translatesAutoresizingMaskIntoConstraints = false
    audio.setImage(UIImage(systemName: "speaker.wave.2"), for: .normal)
    audio.accessibilityLabel = "اكتم الصوت"
    audio.addAction(UIAction { [weak player, weak audio] _ in
      guard let player, let audio else { return }
      player.isMuted.toggle()
      audio.setImage(UIImage(systemName: player.isMuted ? "speaker.slash" : "speaker.wave.2"), for: .normal)
      audio.accessibilityLabel = player.isMuted ? "شغّل الصوت" : "اكتم الصوت"
    }, for: .touchUpInside)
    container.addSubview(audio)
    NSLayoutConstraint.activate([
      audio.topAnchor.constraint(equalTo: container.topAnchor, constant: 5),
      audio.trailingAnchor.constraint(equalTo: container.trailingAnchor, constant: -5),
      audio.widthAnchor.constraint(equalToConstant: 44),
      audio.heightAnchor.constraint(equalToConstant: 44),
    ])
    playbackStatus = item.observe(\.status, options: [.initial, .new]) { [weak self] item, _ in
      if item.status == .failed {
        DispatchQueue.main.async { self?.showPlaybackFailure() }
      }
    }
    player.play()
  }

  private func showPlaybackFailure() {
    privateLoader?.close()
    playerView.player?.pause()
    playerView.player?.replaceCurrentItem(with: nil)
    let message = UILabel(frame: container.bounds)
    message.autoresizingMask = [.flexibleWidth, .flexibleHeight]
    message.text = "تعذر تشغيل الفيديو. أغلق المعاينة وأعد المحاولة."
    message.textAlignment = .center
    message.numberOfLines = 0
    message.backgroundColor = .black
    message.textColor = .white
    container.addSubview(message)
  }

  func view() -> UIView { container }

  deinit {
    privateLoader?.close()
    playbackStatus?.invalidate()
    playerView.player?.pause()
    playerView.player?.replaceCurrentItem(with: nil)
    playerView.willMove(toParent: nil)
    playerView.view.removeFromSuperview()
    playerView.removeFromParent()
  }
}
