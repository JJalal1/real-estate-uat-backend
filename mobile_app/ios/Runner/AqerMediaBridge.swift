import AVFoundation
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
