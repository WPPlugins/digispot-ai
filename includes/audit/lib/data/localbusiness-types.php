<?php
/**
 * schema.org LocalBusiness subtypes Digispot recognizes for Local pack
 * applies_to()/schema checks (Digispot_Page_Role::applies_to(), Local
 * checkers, Digispot_Schema_Validator::recommended()). Not exhaustive —
 * covers the subtypes common to service-area and storefront businesses.
 *
 * @package Digispot_AI
 * @return string[]
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

return array(
	'LocalBusiness', 'Restaurant', 'CafeOrCoffeeShop', 'BarOrPub', 'Bakery',
	'Dentist', 'MedicalBusiness', 'Physician', 'Hospital', 'Pharmacy',
	'Store', 'ClothingStore', 'GroceryStore', 'HardwareStore', 'HomeGoodsStore',
	'ProfessionalService', 'LegalService', 'Attorney', 'AccountingService',
	'HomeAndConstructionBusiness', 'Electrician', 'Plumber', 'RoofingContractor',
	'AutomotiveBusiness', 'AutoRepair', 'AutoDealer',
	'BeautySalon', 'HairSalon', 'DaySpa', 'NailSalon',
	'HealthClub', 'GymOrFitnessCenter', 'RealEstateAgent',
	'InsuranceAgency', 'FinancialService', 'BankOrCreditUnion',
	'ChildCare', 'VeterinaryCare', 'TravelAgency', 'LodgingBusiness', 'Hotel',
	// Types offered by the Local SEO business picker (includes/local-seo/data/business-types.php).
	'AutoBodyShop', 'AutoWash', 'BedAndBreakfast', 'Brewery', 'ConvenienceStore',
	'DryCleaningOrLaundry', 'ElectronicsStore', 'EntertainmentBusiness', 'ExerciseGym', 'Florist',
	'FoodEstablishment', 'FurnitureStore', 'GeneralContractor', 'GolfCourse', 'HVACBusiness',
	'HealthAndBeautyBusiness', 'HousePainter', 'LiquorStore', 'Locksmith', 'MedicalClinic',
	'MovingCompany', 'Notary', 'Optician', 'PetStore', 'SelfStorage',
	'SportsActivityLocation', 'TattooParlor', 'TireShop',
);
