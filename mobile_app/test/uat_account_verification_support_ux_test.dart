import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/account/domain/yemen_admin_divisions.dart';

void main() {
  test('Yemen account-verification dropdown data is complete and unique', () {
    expect(YemenAdminDivisions.governorates.length, 21);
    expect(YemenAdminDivisions.totalDistrictCount, 335);
    expect(YemenAdminDivisions.governorates.toSet().length, 21);
    expect(YemenAdminDivisions.governorates, isNot(contains('أمانة العاصمة')));
    expect(YemenAdminDivisions.districtsFor('صنعاء'), containsAll(['السبعين', 'بني مطر']));

    for (final governorate in YemenAdminDivisions.governorates) {
      final districts = YemenAdminDivisions.districtsFor(governorate);
      expect(districts, isNotEmpty, reason: governorate);
      expect(districts.toSet().length, districts.length, reason: governorate);
    }
  });

  test('legacy governorate spelling is normalized for stored UAT profiles', () {
    expect(YemenAdminDivisions.canonicalGovernorate('ذمار'), 'ذمار');
    expect(YemenAdminDivisions.canonicalGovernorate('ابين'), 'أبين');
    expect(YemenAdminDivisions.canonicalGovernorate('مارب'), 'مأرب');
    expect(YemenAdminDivisions.canonicalGovernorate('امانة العاصمه'),
        'صنعاء');
    expect(YemenAdminDivisions.districtsFor('امانة العاصمه'), YemenAdminDivisions.districtsFor('صنعاء'));
  });
}
