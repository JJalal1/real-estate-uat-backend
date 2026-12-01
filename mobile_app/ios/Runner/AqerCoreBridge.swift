import CryptoKit
import Flutter
import Foundation
import Network
import Security
import UIKit

@available(iOS 13.0, *)
final class AqerCoreBridge {
  private static let storage = AqerSecureStorage()
  private static let storageQueue = DispatchQueue(label: "aqer.ios.secure-store")
  private weak var controller: FlutterViewController?
  private let networkMonitor = NWPathMonitor()
  private var networkRevision = 0
  private var networkState: [String: Any] = ["networkKey": "unknown", "transport": "unknown"]

  var onSessionChanged: ((String?) -> Void)?

  init(controller: FlutterViewController) {
    self.controller = controller
    let messenger = controller.binaryMessenger
    FlutterMethodChannel(name: "real_estate/secure_store", binaryMessenger: messenger)
      .setMethodCallHandler { [weak self] call, result in
        guard let self = self else { return result(FlutterMethodNotImplemented) }
        self.handleStorage(call, result: result)
      }
    FlutterMethodChannel(name: "real_estate/network", binaryMessenger: messenger)
      .setMethodCallHandler { [weak self] call, result in
        guard let self = self else { return result(FlutterMethodNotImplemented) }
        switch call.method {
        case "imageNetworkState": result(self.networkState)
        case "uatNetworkTrace", "imagePrefetchMetrics": result(nil)
        default: result(FlutterMethodNotImplemented)
        }
      }
    FlutterMethodChannel(name: "real_estate/share", binaryMessenger: messenger)
      .setMethodCallHandler { [weak self] call, result in
        guard let self = self, call.method == "shareText" else {
          return result(FlutterMethodNotImplemented)
        }
        self.share((call.arguments as? [String: Any]) ?? [:], result: result)
      }
    FlutterMethodChannel(name: "real_estate/contact", binaryMessenger: messenger)
      .setMethodCallHandler { call, result in
        guard call.method == "openDialer" else { return result(FlutterMethodNotImplemented) }
        let arguments = (call.arguments as? [String: Any]) ?? [:]
        let phone = (arguments["phone"] as? String) ?? ""
        let digits = phone.hasPrefix("+") ? phone.utf8.dropFirst() : phone.utf8.dropFirst(0)
        guard (7...15).contains(digits.count), digits.allSatisfy({ $0 >= 48 && $0 <= 57 }),
          let url = URL(string: "tel:\(phone)") else { return result(false) }
        UIApplication.shared.open(url, options: [:]) { opened in result(opened) }
      }

    Self.storageQueue.async { try? Self.storage.prepare() }
    networkMonitor.pathUpdateHandler = { [weak self] path in self?.updateNetwork(path) }
    networkMonitor.start(queue: .main)
  }

  deinit { networkMonitor.cancel() }

  func sessionToken() throws -> String? {
    try Self.persistedSessionToken()
  }

  static func persistedSessionToken() throws -> String? {
    try storage.readToken()
  }

  private func handleStorage(_ call: FlutterMethodCall, result: @escaping FlutterResult) {
    let method = call.method
    guard ["readToken", "writeToken", "deleteToken", "sealOfflineState", "openOfflineState"]
      .contains(method) else { return result(FlutterMethodNotImplemented) }
    let arguments = (call.arguments as? [String: Any]) ?? [:]
    let storage = Self.storage
    Self.storageQueue.async { [self] in
      do {
        let value: Any?
        switch method {
        case "readToken":
          value = try storage.readToken()
        case "writeToken":
          guard let token = arguments["token"] as? String,
            !token.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else {
            throw AqerSecureStorage.StorageError.invalidValue
          }
          try storage.writeToken(token)
          DispatchQueue.main.async { [self] in
            onSessionChanged?(token)
            result(nil)
          }
          return
        case "deleteToken":
          try storage.deleteToken()
          DispatchQueue.main.async { [self] in
            onSessionChanged?(nil)
            result(nil)
          }
          return
        default:
          guard let input = arguments["value"] as? String, !input.isEmpty,
            input.utf8.count <= 2 * 1024 * 1024 else {
            throw AqerSecureStorage.StorageError.invalidValue
          }
          value = method == "sealOfflineState" ? try storage.seal(input) : try storage.open(input)
        }
        DispatchQueue.main.async { result(value) }
      } catch {
        let isOfflineStorage = method == "sealOfflineState" || method == "openOfflineState"
        let failure = FlutterError(
          code: isOfflineStorage ? "OFFLINE_STORAGE_FAILED" : "SECURE_STORAGE_FAILED",
          message: isOfflineStorage ? "Offline state unavailable." : "Secure session unavailable.",
          details: nil
        )
        DispatchQueue.main.async { result(failure) }
      }
    }
  }

  private func updateNetwork(_ path: NWPath) {
    networkRevision &+= 1
    let connected = path.status == .satisfied
    let transport = path.usesInterfaceType(.wifi) ? "wifi"
      : path.usesInterfaceType(.cellular) ? "cellular" : "other"
    networkState = [
      "metered": path.isExpensive,
      "dataSaver": path.isConstrained,
      // Dart probes its own API whenever the route is viable or can become viable.
      "networkAvailable": path.status != .unsatisfied,
      "connected": connected,
      "validated": false,
      "transport": transport,
      "networkKey": path.status == .unsatisfied ? "none" : "ios-\(networkRevision)",
    ]
  }

  private func share(_ arguments: [String: Any], result: FlutterResult) {
    let text = ((arguments["text"] as? String) ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
    guard !text.isEmpty else {
      return result(FlutterError(code: "SHARE_EMPTY", message: "Nothing to share.", details: nil))
    }
    guard let controller = controller, controller.viewIfLoaded?.window != nil else {
      return result(FlutterError(code: "SHARE_FAILED", message: "Sharing is unavailable.", details: nil))
    }
    var presenter: UIViewController = controller
    while let next = presenter.presentedViewController, !next.isBeingDismissed { presenter = next }
    guard presenter.presentedViewController == nil, !(presenter is UIActivityViewController) else {
      return result(FlutterError(code: "SHARE_FAILED", message: "Sharing is unavailable.", details: nil))
    }
    let subject = ((arguments["subject"] as? String) ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
    let sheet = UIActivityViewController(activityItems: [AqerShareItem(text: text, subject: subject)], applicationActivities: nil)
    if let popover = sheet.popoverPresentationController {
      popover.sourceView = presenter.view
      popover.sourceRect = CGRect(x: presenter.view.bounds.midX, y: presenter.view.bounds.midY, width: 1, height: 1)
      popover.permittedArrowDirections = []
    }
    presenter.present(sheet, animated: true)
    result(nil)
  }
}

@available(iOS 13.0, *)
private final class AqerSecureStorage {
  enum StorageError: Error { case invalidValue, keychain(OSStatus) }

  private enum Item: String { case token, offlineKey }
  private let service = (Bundle.main.bundleIdentifier ?? "aqer") + ".secure.v1"
  private let setupLock = NSLock()
  private var didPrepare = false
  private let aad = Data("aqer.offline.v1".utf8)

  func prepare() throws {
    setupLock.lock()
    defer { setupLock.unlock() }
    if didPrepare { return }

    let manager = FileManager.default
    let support = try manager.url(for: .applicationSupportDirectory, in: .userDomainMask,
      appropriateFor: nil, create: true)
    let installation = support.appendingPathComponent("aqer-device-v1", isDirectory: true)
    for var folder in [installation, support.appendingPathComponent("offline_v1", isDirectory: true),
      support.appendingPathComponent("listing_recovery", isDirectory: true)] {
      try manager.createDirectory(at: folder, withIntermediateDirectories: true,
        attributes: [.protectionKey: FileProtectionType.completeUntilFirstUserAuthentication])
      var values = URLResourceValues()
      values.isExcludedFromBackup = true
      try folder.setResourceValues(values)
    }

    // A new sandbox starts with a fresh session even if a prior install left Keychain items.
    let marker = installation.appendingPathComponent("initialized")
    if !manager.fileExists(atPath: marker.path) {
      try remove(.token)
      try remove(.offlineKey)
      try Data([1]).write(to: marker, options: [.atomic, .completeFileProtectionUntilFirstUserAuthentication])
    }
    didPrepare = true
  }

  func readToken() throws -> String? {
    try prepare()
    guard let data = try read(.token) else { return nil }
    guard let token = String(data: data, encoding: .utf8) else { throw StorageError.invalidValue }
    return token
  }

  func writeToken(_ token: String) throws {
    try prepare()
    let value = Data(token.utf8)
    let status = SecItemUpdate(query(.token) as CFDictionary, [kSecValueData as String: value] as CFDictionary)
    if status == errSecItemNotFound {
      try requireSuccess(insert(value, for: .token))
    } else {
      try requireSuccess(status)
    }
  }

  func deleteToken() throws {
    try prepare()
    try remove(.token)
  }

  func seal(_ value: String) throws -> String {
    try prepare()
    let sealed = try AES.GCM.seal(Data(value.utf8), using: offlineKey(create: true), authenticating: aad)
    guard let combined = sealed.combined else { throw StorageError.invalidValue }
    return combined.base64EncodedString()
  }

  func open(_ value: String) throws -> String {
    try prepare()
    guard let combined = Data(base64Encoded: value), combined.count > 28 else { throw StorageError.invalidValue }
    let box = try AES.GCM.SealedBox(combined: combined)
    let plaintext = try AES.GCM.open(box, using: offlineKey(create: false), authenticating: aad)
    guard let text = String(data: plaintext, encoding: .utf8) else { throw StorageError.invalidValue }
    return text
  }

  private func offlineKey(create: Bool) throws -> SymmetricKey {
    if let existing = try read(.offlineKey) {
      guard existing.count == 32 else { throw StorageError.invalidValue }
      return SymmetricKey(data: existing)
    }
    guard create else { throw StorageError.invalidValue }
    let key = SymmetricKey(size: .bits256)
    let status = insert(key.withUnsafeBytes { Data($0) }, for: .offlineKey)
    if status == errSecDuplicateItem { return try offlineKey(create: false) }
    try requireSuccess(status)
    return key
  }

  private func query(_ item: Item) -> [String: Any] {
    [kSecClass as String: kSecClassGenericPassword, kSecAttrService as String: service,
      kSecAttrAccount as String: item.rawValue, kSecAttrSynchronizable as String: false]
  }

  private func read(_ item: Item) throws -> Data? {
    var request = query(item)
    request[kSecReturnData as String] = true
    request[kSecMatchLimit as String] = kSecMatchLimitOne
    var value: CFTypeRef?
    let status = SecItemCopyMatching(request as CFDictionary, &value)
    if status == errSecItemNotFound { return nil }
    try requireSuccess(status)
    guard let data = value as? Data else { throw StorageError.invalidValue }
    return data
  }

  private func insert(_ value: Data, for item: Item) -> OSStatus {
    var attributes = query(item)
    attributes[kSecValueData as String] = value
    attributes[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
    return SecItemAdd(attributes as CFDictionary, nil)
  }

  private func remove(_ item: Item) throws {
    let status = SecItemDelete(query(item) as CFDictionary)
    if status != errSecItemNotFound { try requireSuccess(status) }
  }

  private func requireSuccess(_ status: OSStatus) throws {
    if status != errSecSuccess { throw StorageError.keychain(status) }
  }
}

private final class AqerShareItem: NSObject, UIActivityItemSource {
  private let text: String
  private let subject: String

  init(text: String, subject: String) {
    self.text = text
    self.subject = subject
  }

  func activityViewControllerPlaceholderItem(_ activityViewController: UIActivityViewController) -> Any { text }

  func activityViewController(_ activityViewController: UIActivityViewController,
    itemForActivityType activityType: UIActivity.ActivityType?) -> Any? { text }

  func activityViewController(_ activityViewController: UIActivityViewController,
    subjectForActivityType activityType: UIActivity.ActivityType?) -> String { subject }
}
