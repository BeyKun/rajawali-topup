import Api from './Api'
import CaptchaChallengeController from './CaptchaChallengeController'
import Admin from './Admin'
import Settings from './Settings'
const Controllers = {
    Api: Object.assign(Api, Api),
CaptchaChallengeController: Object.assign(CaptchaChallengeController, CaptchaChallengeController),
Admin: Object.assign(Admin, Admin),
Settings: Object.assign(Settings, Settings),
}

export default Controllers