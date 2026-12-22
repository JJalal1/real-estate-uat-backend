import XCTest

@MainActor
final class AqariGoogleProbe: XCTestCase {
    func testGoogleAuthenticationUIOpensWithoutEnteringCredentials() throws {
        continueAfterFailure = false
        let app = XCUIApplication(bundleIdentifier: "com.aqer.yemen.ios.uat")
        app.activate()
        let button = app.buttons["الدخول باستخدام Google"]
        XCTAssertTrue(button.waitForExistence(timeout: 25), "AQARI_GOOGLE_GATE_NOT_VISIBLE")
        button.tap()

        let safari = XCUIApplication(bundleIdentifier: "com.apple.SafariViewService")
        let browser = XCUIApplication(bundleIdentifier: "com.apple.mobilesafari")
        let springboard = XCUIApplication(bundleIdentifier: "com.apple.springboard")
        let applications = [app, safari, browser, springboard]
        let deadline = Date().addingTimeInterval(70)
        var continued = false
        while Date() < deadline {
            if !continued {
                for application in applications where application.state != .notRunning {
                    let alert = application.alerts.firstMatch
                    for label in ["Continue", "متابعة", "استمرار"] {
                        let control = alert.buttons[label]
                        if control.exists && control.isHittable {
                            control.tap()
                            continued = true
                            break
                        }
                    }
                }
            }
            for application in applications where application.state != .notRunning {
                let error = application.staticTexts.matching(NSPredicate(format:
                    "label CONTAINS[c] 'invalid_client' OR label CONTAINS[c] 'redirect_uri_mismatch' OR label CONTAINS[c] 'providerConfigurationError' OR label CONTAINS[c] 'google_sdk_unavailable'"))
                XCTAssertEqual(error.count, 0, "AQARI_GOOGLE_PROVIDER_CONFIGURATION_REJECTED")
                let page = application.webViews.firstMatch
                if page.exists {
                    let email = page.textFields.matching(NSPredicate(format:
                        "identifier == 'identifierId' OR label CONTAINS[c] 'Email or phone' OR label CONTAINS[c] 'البريد الإلكتروني' OR placeholderValue CONTAINS[c] 'Email'"))
                    if email.firstMatch.exists {
                        // The CI simulator has no Google account. Stop before
                        // personal credentials; this is not an IAP login PASS.
                        let image = XCTAttachment(screenshot: XCUIScreen.main.screenshot())
                        image.name = "GoogleSignInBeforeCredentials"
                        image.lifetime = .keepAlways
                        add(image)
                        print("AQARI_GOOGLE_AUTH_UI_REACHED_NO_CREDENTIALS_ENTERED")
                        return
                    }
                }
            }
            Thread.sleep(forTimeInterval: 1)
        }
        XCTFail("AQARI_GOOGLE_AUTH_UI_NOT_REACHED")
    }
}

