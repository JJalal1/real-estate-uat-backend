# Build a separate UI-test driver for the already archived and installed app.
# The driver's target has no app dependency and does not rebuild Runner.app.
require 'xcodeproj'
require 'fileutils'

directory = ARGV.fetch(0)
FileUtils.mkdir_p(directory)
project = Xcodeproj::Project.new(File.join(directory, 'AqariGoogleProbe.xcodeproj'))
target = project.new_target(:ui_test_bundle, 'AqariGoogleProbe', :ios, '15.0')
target.build_configurations.each do |configuration|
  configuration.build_settings.merge!({
    'PRODUCT_BUNDLE_IDENTIFIER' => 'com.aqer.yemen.ios.uat.googleprobe',
    'GENERATE_INFOPLIST_FILE' => 'YES',
    'SWIFT_VERSION' => '5.0',
    'CODE_SIGNING_ALLOWED' => 'NO',
    'SDKROOT' => 'iphonesimulator',
    'SUPPORTED_PLATFORMS' => 'iphonesimulator',
    'IPHONEOS_DEPLOYMENT_TARGET' => '15.0',
    'TARGETED_DEVICE_FAMILY' => '1',
    'LD_RUNPATH_SEARCH_PATHS' => '$(inherited) @executable_path/Frameworks @loader_path/Frameworks'
  })
end
file = project.main_group.new_file(File.expand_path('ios_google_ui_probe.swift', __dir__))
target.source_build_phase.add_file_reference(file)
project.save
scheme = Xcodeproj::XCScheme.new
scheme.add_build_target(target, false)
scheme.add_test_target(target)
scheme.test_action.build_configuration = 'Debug'
scheme.save_as(project.path, 'AqariGoogleProbe', true)

