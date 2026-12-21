<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class AppSetting extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;
    protected $fillable = [ 'site_name', 'site_email', 'site_description', 'site_copyright', 'facebook_url', 'twitter_url', 'linkedin_url' , 'instagram_url', 'support_email', 'support_number', 'notification_settings', 'auto_assign', 'distance_unit', 'distance', 'otp_verify_on_pickup_delivery', 'currency', 'currency_code', 'currency_position', 'is_vehicle_in_order', 'language_option','color' ,'prefix','backup_type','backup_email','is_bidding_in_order','is_sms_order','admin_login_button'];

    public $timestamps = false;

	protected static function getData()
    {
		$data =	self::get()->first();

		if($data == null){
			$data = new self;
		}

        $data->site_logo = getSingleMedia($data,'site_logo');
		$data->site_favicon = getSingleMedia($data,'site_favicon');

		return $data;
	}

	public function setLanguageOptionAttribute($value)
    {
        $this->attributes['language_option'] = isset($value) ? json_encode($value):null;
    }

    public function getLanguageOptionAttribute($value)
    {
        $val = isset($value) ? json_decode($value, true) : null;

        if($val == null){
            $val = collect(languagesArray())->pluck('id')->toArray();
        }

        if(!in_array(ENV('DEFAULT_LANGUAGE'), $val)){
            array_push($val, ENV('DEFAULT_LANGUAGE'));
        }

        return $val;
    }

    protected $casts = [
        'auto_assign' => 'integer',
        'otp_verify_on_pickup_delivery' => 'integer',
        'distance' => 'double',
        'is_vehicle_in_order' => 'integer',
        'max_active_orders' => 'integer',
        'gps_max_age_minutes' => 'integer',
        'initial_search_radius_km' => 'double',
        'search_radius_step_km' => 'double',
        'max_search_radius_km' => 'double',
        'auto_assign_retry_interval_seconds' => 'integer',
        'max_initial_search_duration_minutes' => 'integer',
        'assignment_response_timeout_seconds' => 'integer',
        'close_driver_tolerance_meters' => 'integer',
    ];

    // Auto-Assign V2 settings (Phase 1): not exposed by the public appsetting API, not mass-assignable
    protected $hidden = [
        'max_active_orders',
        'gps_max_age_minutes',
        'initial_search_radius_km',
        'search_radius_step_km',
        'max_search_radius_km',
        'auto_assign_retry_interval_seconds',
        'max_initial_search_duration_minutes',
        'assignment_response_timeout_seconds',
        'close_driver_tolerance_meters',
    ];
    public function getNotificationSettingsAttribute($value)
    {
        return (!empty($value) && is_string($value)) ? json_decode($value, true) : [];
    }

    public function setNotificationSettingsAttribute($value)
    {
        $this->attributes['notification_settings'] = isset($value) ? json_encode($value) : null;
    }
}
